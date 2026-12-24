<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\RoleResolver;
use App\Builds\ProjectOwners;
use App\Domains\OrganisationOwners;
use App\Models\NotificationDigestItem;
use App\Models\NotificationSubscription;
use App\Models\NotificationSuppression;
use App\Models\Project;
use App\Models\User;
use App\Webhooks\Outgoing\OutgoingWebhooks;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * The one place a §8.18.1 event becomes a message.
 *
 * 🛑 **Sole call site, for §4.3's reason applied to notifications.** Before
 * this class, `BuildGovernor` mailed `ProjectOwners::of()` directly and queued
 * a webhook beside it — two destinations, two pieces of code, and no shared
 * answer to "who wants this". Every other event in the catalogue had neither.
 * So a second producer would have been a second policy: one that consulted
 * nobody's preferences, respected no unsubscribe and left no digest. The
 * architecture test `test_every_catalogue_event_has_a_producer` counts the
 * other direction — an event nobody dispatches — because a catalogue entry
 * with no producer is a promise in a table.
 *
 * The order of the three questions below is the whole design, and it is the
 * order a complaint arrives in:
 *
 *   1. **Suppression first.** §8.18.4's unsubscribe and bounce handling, asked
 *      before anything is rendered. An unsubscribe that is consulted after the
 *      message is built is an unsubscribe that races the send.
 *   2. **Subscriptions second**, with the default below where a user has
 *      expressed nothing.
 *   3. **Cadence last**, because a deferred item still has to have passed both
 *      gates — queueing first would mean a digest that mails an address which
 *      unsubscribed in the meantime.
 */
final class Notifications
{
    /**
     * @param  OrganisationContext  $context  reads across organisations
     * @param  OutgoingWebhooks  $webhooks  signs, sends and retries outgoing webhooks (§8.19.4)
     * @param  RoleResolver  $roles  the roles a person holds, as one union over the scope chain
     * @param  Suppressions  $suppressions  the addresses that must not be mailed (§8.18.4)
     */
    public function __construct(
        private readonly OrganisationContext $context,
        private readonly OutgoingWebhooks $webhooks,
        private readonly RoleResolver $roles,
        private readonly Suppressions $suppressions,
    ) {}

    /**
     * An account-security notice to one address, outside every preference.
     *
     * 🛑 §8.18.4's preference centre, digests and unsubscribe exist for events
     * a person chose to hear about. A notice that an account's recovery
     * channel is changing is not one of those: it must reach its address
     * whatever any preference says, as Fortify's own password-reset mail does
     * from inside the framework. Sent from here, the one dispatcher, so that
     * "who is told when an e-mail address changes" stays answerable in this
     * file (RM-66).
     */
    public function accountSecurity(string $address, Notification $message): void
    {
        NotificationFacade::route('mail', $address)->notify($message);
    }

    /**
     * Tell one person about an event that is only theirs (§8.18.1):
     * {@see NotificationAudience::Subject}.
     *
     * 🛑 By address and outside every preference, as {@see self::accountSecurity()}
     * is. Nobody else is told, whatever they subscribed to, and the person
     * cannot have been unsubscribed by whoever is in their account.
     *
     * 🛑 A mail server that refuses the message does not undo what the message
     * is about. The password is already reset and the person already erased,
     * so the failure is logged and the caller carries on. The address is not
     * logged: after an erasure it would be the one copy left.
     *
     * @param  array<string, mixed>  $data  identifiers, links and codes only (§8.22.5)
     *
     * @throws \LogicException when the event is not addressed to one person
     */
    public function tellSubject(NotificationEvent $event, string $address, array $data = []): void
    {
        if ($event->defaultAudience() !== NotificationAudience::Subject) {
            throw new \LogicException("{$event->value} is not addressed to one person; dispatch() it");
        }

        $this->toAddress($event, $address, $data);
    }

    /**
     * Tell the installation's owners about a fact that belongs to no
     * organisation (§8.10.10), by mail and outside every preference: the
     * preferences are an organisation's, and this is the installation's.
     *
     * @param  array<string, mixed>  $data  identifiers, links and codes only (§8.22.5)
     * @return int how many owners' messages the mail server took
     *
     * @throws \LogicException when the event belongs to an organisation or a person
     */
    public function tellInstallationOwners(NotificationEvent $event, array $data = []): int
    {
        if ($event->isSubscribable() || $event->defaultAudience() !== NotificationAudience::InstallationOwners) {
            throw new \LogicException("{$event->value} does not belong to the installation itself");
        }

        $told = 0;

        foreach ($this->installationOwners() as $owner) {
            $told += $this->toAddress($event, $owner->email, $data) ? 1 : 0;
        }

        return $told;
    }

    /**
     * Mail one address. A mail server that refuses is logged, without the
     * address, and reported as false.
     *
     * @param  array<string, mixed>  $data
     */
    private function toAddress(NotificationEvent $event, string $address, array $data): bool
    {
        try {
            $this->accountSecurity($address, new CatalogueNotification($event, $data));
        } catch (TransportExceptionInterface $failure) {
            Log::channel(config()->string('docup.notifications.log_channel', 'stack'))->error(
                'notification.not_sent',
                ['event' => $event->value, 'exception' => $failure::class],
            );

            return false;
        }

        return true;
    }

    /** @return list<User> */
    private function installationOwners(): array
    {
        return $this->context->acrossAllOrganisations(
            fn (): array => array_values(
                User::query()
                    ->whereIn('id', $this->roles->installationOwnerIds())
                    ->get()
                    ->all(),
            ),
        );
    }

    /**
     * Dispatch one catalogue event (§8.18.1).
     *
     * @param  array<string, mixed>  $data  identifiers and codes only (§8.22.5)
     * @param  Notification|null  $message  the producer's own prose, where it has some
     * @return DispatchOutcome what went where, for the caller's log and for tests
     *
     * @throws \LogicException when the event is about one person, or belongs to no organisation
     */
    public function dispatch(
        NotificationEvent $event,
        string $organisationId,
        ?string $projectId = null,
        array $data = [],
        ?Notification $message = null,
    ): DispatchOutcome {
        /*
         * 🛑 Refused rather than sent to a default. Everybody subscribed to
         * every event would otherwise receive a colleague's password reset,
         * and a disclosure cannot be withdrawn (§9.4's `api-028`).
         */
        if (! $event->isSubscribable()) {
            throw new \LogicException("{$event->value} has no organisation to tell; use tellSubject() or tellInstallationOwners()");
        }

        /*
         * §8.19.4's endpoints are their own subscription: a row in
         * `webhook_endpoints` naming this event IS the request, so it is not
         * filtered by the per-user model below. Queued first and unconditionally
         * because an integration is machinery — it has no mailbox to bounce and
         * no preference centre to visit, and an outage in the mail path must
         * not stop a chat room being told a build failed.
         */
        $queued = count($this->webhooks->queue($event, $organisationId, $projectId, $data));

        $sent = 0;
        $deferred = 0;
        $suppressed = 0;

        $recipients = $this->recipientsFor($event, $organisationId, $projectId);

        foreach ($recipients as [$user, $subscription]) {
            if ($this->isSuppressed($event, $user, $organisationId)) {
                $suppressed++;

                continue;
            }

            if ($subscription->digest->isDeferred()) {
                $this->defer($event, $user, $subscription, $organisationId, $projectId, $data);
                $deferred++;

                continue;
            }

            $this->send($event, $user, $subscription, $projectId, $data, $message);
            $sent++;
        }

        return new DispatchOutcome($event, $sent, $deferred, $suppressed, $queued);
    }

    // ------------------------------------------------------------- recipients

    /**
     * Who wants this event, and on what terms.
     *
     * 🛑 **An explicit row replaces the default; it does not add to it.** A
     * user with any subscription in this organisation has visited the
     * preference centre and said what they want, so the default must not keep
     * mailing them about everything else — that is the bug a preference centre
     * exists to fix, and "your settings are respected except for the ones you
     * did not mention" is indistinguishable from a broken toggle.
     *
     * 🛑 And the default itself exists because of §8.18.2: "Build-failure email
     * MUST exist. Read the Docs mails on every failed build of a tracked
     * version, and a migrating team notices its absence within a day." A
     * strictly opt-in model would mean a fresh installation mails nobody until
     * somebody finds a settings page, which is the absence that requirement is
     * about. So project owners are treated as subscribed to project-scoped
     * events by mail, immediately, until they say otherwise.
     *
     * @return list<array{0: User, 1: NotificationSubscription}>
     */
    public function recipientsFor(
        NotificationEvent $event,
        string $organisationId,
        ?string $projectId,
    ): array {
        $recipients = [];

        /** @var list<NotificationSubscription> $rows */
        $rows = $this->context->acrossAllOrganisations(
            fn (): array => NotificationSubscription::query()
                ->where('organisation_id', $organisationId)
                ->with('user')
                ->get()
                ->all(),
        );

        $expressed = [];

        foreach ($rows as $row) {
            $expressed[$row->user_id] = true;
        }

        /*
         * 🛑 One row per person and channel: the most specific that matches.
         * A weekly row for every event and an immediate row for one
         * project's build failures both matched that failure, so it was
         * mailed at once and again in the digest, and "everything weekly but
         * this" could not be said (RM-800, B33-24). Project and event beat
         * event alone, which beats project alone, which beats the wildcard.
         */
        $chosen = [];

        foreach ($rows as $row) {
            if (! $row->covers($event, $projectId)) {
                continue;
            }

            $key = $row->user_id.'|'.$row->channel->value;

            if (! isset($chosen[$key]) || self::specificity($row) > self::specificity($chosen[$key])) {
                $chosen[$key] = $row;
            }
        }

        foreach ($chosen as $row) {
            $user = $row->user;

            if ($user instanceof User && $this->mayStillHear($user, $event, $organisationId, $projectId)) {
                $recipients[] = [$user, $row];
            }
        }

        foreach ($this->defaultRecipients($event, $organisationId, $projectId) as $user) {
            if (array_key_exists($user->id, $expressed)) {
                continue;   // they have said what they want; see the note above
            }

            $recipients[] = [$user, $this->defaultSubscription($organisationId, $user)];
        }

        return $recipients;
    }

    /** How narrowly a subscription names what it covers: event over project, both over either. */
    private static function specificity(NotificationSubscription $row): int
    {
        return ($row->event !== null ? 2 : 0) + ($row->project_id !== null ? 1 : 0);
    }

    /**
     * Whether a subscriber may still be told this (RM-671, §8.18.1).
     *
     * 🛑 Asked at send time, every time. A subscription outlived the access it
     * was made with: a member whose roles were all revoked went on receiving
     * private project names, version names and failure codes. A project's
     * event needs the project; any other needs the organisation; and break-glass
     * openings and policy reachability, which describe who may read what,
     * need `audit.read` as well. Public for the digest, which asks again
     * when it sends what was held.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string|null  $projectId  raw 16 bytes, for a project's event
     */
    public function mayStillHear(User $user, NotificationEvent $event, string $organisationId, ?string $projectId): bool
    {
        $project = $projectId === null
            ? null
            : $this->context->acrossAllOrganisations(static fn (): ?Project => Project::query()->whereKey($projectId)->first());

        $sees = $project instanceof Project
            ? $user->can(Capability::ProjectView->value, $project) === true
            : $user->can(Capability::OrganisationView->value, $organisationId) === true;

        if (! $sees) {
            return false;
        }

        if (in_array($event, [NotificationEvent::BreakGlassOpened, NotificationEvent::PolicyReachabilityChanged], true)) {
            return $user->can(Capability::AuditRead->value, $organisationId) === true;
        }

        return true;
    }

    /**
     * §8.18.2's floor: who this event reaches when nobody has said otherwise.
     *
     * 🛑 **The event decides, through {@see NotificationEvent::defaultAudience()}.**
     * Four producers used to decide here instead, one each, and the four
     * disagreed: `BuildGovernor` looped over project owners, `BreakGlass`
     * called the facade with organisation owners, and two notification classes
     * carried a static `dispatch()` that looked owners up a third and fourth
     * time. Nothing could answer "who is told about a certificate failure"
     * without reading four files, and three of the four could not be
     * unsubscribed from at all.
     *
     * 🛑 A {@see NotificationAudience::Subject} event reaches nobody here: it
     * goes to one address through {@see self::tellSubject()}, and never
     * falls back to owners.
     *
     * @return list<User>
     */
    private function defaultRecipients(
        NotificationEvent $event,
        string $organisationId,
        ?string $projectId,
    ): array {
        return match ($event->defaultAudience()) {
            NotificationAudience::ProjectOwners => $projectId === null
                ? []
                : $this->context->acrossAllOrganisations(function () use ($projectId): array {
                    $project = Project::query()->whereKey($projectId)->first();

                    return $project instanceof Project ? ProjectOwners::of($project) : [];
                }),

            NotificationAudience::OrganisationOwners => $this->context->acrossAllOrganisations(
                fn (): array => OrganisationOwners::of($organisationId),
            ),

            NotificationAudience::Subject => [],

            NotificationAudience::InstallationOwners => $this->installationOwners(),
        };
    }

    /**
     * The terms the default applies on: mail, immediately, every event.
     *
     * Built rather than stored, and never saved. A seeded row would be a
     * preference the user never expressed, which the preference centre would
     * then show them as a choice they had made.
     */
    private function defaultSubscription(string $organisationId, User $user): NotificationSubscription
    {
        $subscription = new NotificationSubscription;

        $subscription->organisation_id = $organisationId;
        $subscription->user_id = $user->id;
        $subscription->project_id = null;
        $subscription->event = null;
        $subscription->channel = NotificationChannel::Mail;
        $subscription->digest = DigestCadence::Immediate;

        return $subscription;
    }

    // ------------------------------------------------------------ suppression

    /**
     * §8.18.4's unsubscribe and bounce handling.
     *
     * 🛑 Asked of the **address**, not of the user: a bounce is a fact about a
     * mailbox, and two accounts can share one. Matching on the user id would
     * let a renamed account keep writing to a dead address.
     */
    public function isSuppressed(NotificationEvent $event, User $user, string $organisationId): bool
    {
        $address = $user->email;

        if ($address === '') {
            return true;    // nothing to write to is a suppression, not an error
        }

        /** @var list<NotificationSuppression> $rows */
        $rows = $this->context->acrossAllOrganisations(
            fn (): array => NotificationSuppression::query()
                ->where('address', $address)
                ->where(function ($query) use ($organisationId): void {
                    $query->whereNull('organisation_id')
                        ->orWhere('organisation_id', $organisationId);
                })
                ->get()
                ->all(),
        );

        foreach ($rows as $row) {
            if ($row->suppresses($event)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Send one §8.18.4 digest.
     *
     * 🛑 **Here and not in the command, so {@see Notifications} stays the one
     * place a notification leaves.** The worker decides *when* and *what is
     * owed*; this decides *whether* and *how*, which is the same pair of
     * questions the immediate path answers. A send in the command would be a
     * fifth sender, and `ArchitectureTest` refuses one.
     *
     * The suppression check is the caller's because the worker has already
     * claimed the rows and wants the outcome either way.
     *
     * @param  list<NotificationDigestItem>  $items
     * @return DigestOutcome sent, refused for the recipient, or not taken by the server
     */
    public function sendDigest(User $user, DigestCadence $cadence, array $items): DigestOutcome
    {
        if ($items === []) {
            return DigestOutcome::Sent;
        }

        /*
         * 🛑 A mail failure is this person's, never the run's (RM-677,
         * §8.18.4). It escaped, so the digest whose items were already
         * claimed was lost and nobody after them was served, on every run
         * while the mail server was down. Recorded as an immediate send's
         * failure is, and answered so the command can release the items.
         */
        try {
            AttachUnsubscribeHeader::during(
                $user,
                $items[0]->event,
                function () use ($user, $cadence, $items): void {
                    $user->notify(new DigestNotification($cadence, $items));
                },
            );
        } catch (TransportExceptionInterface $failure) {
            $this->bounced($user, $items[0]->event, $failure);

            return MailRefusal::reasonFrom($failure) === null ? DigestOutcome::NotSent : DigestOutcome::RecipientRefused;
        }

        return DigestOutcome::Sent;
    }

    // ---------------------------------------------------------------- sending

    /**
     * Queue a fact for a later digest (§8.18.4).
     *
     * @param  array<string, mixed>  $data
     */
    private function defer(
        NotificationEvent $event,
        User $user,
        NotificationSubscription $subscription,
        string $organisationId,
        ?string $projectId,
        array $data,
    ): void {
        $this->context->acrossAllOrganisations(function () use (
            $event, $user, $subscription, $organisationId, $projectId, $data
        ): void {
            NotificationDigestItem::query()->create([
                'organisation_id' => $organisationId,
                'user_id' => $user->id,
                'project_id' => $projectId,
                'event' => $event->value,
                'payload' => $data,
                'digest' => $subscription->digest->value,
            ]);
        });
    }

    /**
     * Send one message now, on the subscription's channel.
     *
     * 🛑 The producer's prose where it has some, and
     * {@see CatalogueNotification} where it has not — never silence. An event
     * in the catalogue with no message is a subscription an operator can tick
     * that then delivers nothing, which is §8.18.5's complaint wearing a
     * preference centre.
     *
     * @param  array<string, mixed>  $data
     */
    private function send(
        NotificationEvent $event,
        User $user,
        NotificationSubscription $subscription,
        ?string $projectId,
        array $data,
        ?Notification $message = null,
    ): void {
        $message ??= new CatalogueNotification($event, $data, $projectId);

        match ($subscription->channel) {
            /*
             * 🛑 §8.18.3's `log` driver, and the one place the fallback is
             * decided: a `mail` subscription on an installation whose mailer
             * writes to the log is still delivered — to the log — rather than
             * dropped. §8.18.5's complaint is silent failure, and a channel
             * that quietly does nothing is exactly that.
             */
            NotificationChannel::Mail => $this->mailOrLog($user, $message, $event, $data),
            NotificationChannel::Log => $this->toLog($event, $user, $data),
            /*
             * The webhook channel is already satisfied by `dispatch()`'s
             * unconditional queue: §8.19.4's endpoint row is the subscription,
             * and sending twice because a user also ticked the box would be
             * two signed deliveries of one event.
             */
            NotificationChannel::Webhook => null,
        };
    }

    /** @param  array<string, mixed>  $data */
    private function mailOrLog(
        User $user,
        Notification $message,
        NotificationEvent $event,
        array $data,
    ): void {
        try {
            AttachUnsubscribeHeader::during(
                $user,
                $event,
                function () use ($user, $message): void {
                    $user->notify($message);
                },
            );
        } catch (TransportExceptionInterface $failure) {
            $this->bounced($user, $event, $failure);

            return;
        }

        if (! self::mailLeaves()) {
            /*
             * Written as well, not instead: Laravel's `log` mailer already
             * writes the rendered body, but at `debug` and under a mail
             * channel an operator grepping for a build failure will not think
             * to read. §8.18.5 is about the operator finding out.
             */
            $this->toLog($event, $user, $data);
        }
    }

    /**
     * Whether mail sent here reaches anybody. The `log` and `array` mailers
     * keep every message on this server, so a page that promises an email
     * asks this first (RM-336) rather than promising what will not arrive.
     *
     * No cast: `config()` answers `mixed`, and a cast would turn a mis-set
     * array or null into a string that compares equal to nothing.
     */
    public static function mailLeaves(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array'], true);
    }

    /**
     * §8.18.4's bounce handling, for the half of it SMTP tells us about.
     *
     * 🛑 **Logged always, never swallowed, and recorded only when it is about
     * the recipient.** The exception used to travel up into whatever was
     * building a project, so a dead mailbox could fail a build, and a
     * caught-and-ignored one would be §8.18.5's silent failure exactly. The
     * suppression is what stops the next twenty notifications hammering the
     * same dead address, and {@see MailRefusal} is what tells that address from
     * every other when the mail server is down.
     */
    private function bounced(User $user, NotificationEvent $event, \Throwable $failure): void
    {
        $reply = $failure->getMessage();

        $reason = MailRefusal::reasonFrom($failure);

        if ($reason !== null) {
            $this->suppressions->record(
                address: $user->email,
                reason: $reason,
                detail: mb_substr($reply, 0, 512),
            );
        }

        /*
         * §8.18.5's requirement one layer down from `docup:doctor`: the
         * operator has to be able to find out. At `error`, with the recipient
         * named by id rather than address (§8.22.8), and carrying the server's
         * own sentence because that is the only thing that says *why*.
         */
        Log::channel(config()->string('docup.notifications.log_channel', 'stack'))->error(
            $reason === null ? 'notification.not_sent' : 'notification.bounced',
            [
                'event' => $event->value,
                'recipient_id' => bin2hex($user->id),
                'permanent' => $reason === SuppressionReason::HardBounce,
                'reply' => mb_substr($reply, 0, 512),
            ],
        );
    }

    /** @param  array<string, mixed>  $data */
    private function toLog(NotificationEvent $event, User $user, array $data): void
    {
        /*
         * 🛑 §8.22.5's rule: identifiers, codes and references. The recipient
         * is named by id rather than address, because an application log is not
         * a place personal data is retained (§8.22.8) and an address in a log
         * outlives every retention policy that governs the table it came from.
         */
        Log::channel(config()->string('docup.notifications.log_channel', 'stack'))->info(
            'notification.'.$event->value,
            ['recipient_id' => bin2hex($user->id), 'event' => $event->value] + $data,
        );
    }
}
