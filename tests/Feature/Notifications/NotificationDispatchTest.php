<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\NotificationDigestItem;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Notifications\CatalogueNotification;
use App\Notifications\DigestCadence;
use App\Notifications\DispatchOutcome;
use App\Notifications\NotificationAudience;
use App\Notifications\NotificationChannel;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\Notifications\Subscriptions;
use App\Notifications\SuppressionReason;
use App\Notifications\Suppressions;
use App\Support\Uuid;
use App\Webhooks\Outgoing\Endpoints;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * §8.18.1's subscription model, and §8.18.4's three gates.
 *
 * 🛑 **The order of the gates is what these assert, not merely that each one
 * works.** {@see Notifications} asks suppression, then subscription, then
 * cadence, and every other order has a bug in it: a digest queued before the
 * suppression check is a digest that mails an unsubscribed address days
 * later, and a message rendered before the suppression check is an unsubscribe
 * that races the send.
 *
 * 🛑 **The audience tests exist because four producers used to decide this
 * for themselves**, each differently, and nothing could be read to answer
 * "who is told about a certificate failure". {@see NotificationAudience} is
 * now the answer and these are what hold it to it.
 */
final class NotificationDispatchTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private User $projectOwner;

    private User $organisationOwner;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Notified',
            'slug' => 'notif-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'notif-'.bin2hex(random_bytes(3)),
            'name' => 'Notified',
            'visibility' => 'public',
        ]);

        $this->projectOwner = $this->user('project-owner');
        $this->organisationOwner = $this->user('org-owner');
        $this->stranger = $this->user('stranger');

        $this->assign($this->projectOwner, Role::ProjectAdmin, 'project', $this->project->id);
        $this->assign($this->organisationOwner, Role::OrgAdmin, 'organisation', $this->organisation->id);
    }

    public function test_a_project_scoped_event_reaches_the_projects_owners_by_default(): void
    {
        $outcome = $this->dispatch(NotificationEvent::BuildFailed, $this->project->id);

        /*
         * Two, and the second one is the role model rather than a surprise:
         * {@see \App\Builds\ProjectOwners::of()} admits `project_admin`,
         * `org_admin` and `installation_owner`, so an organisation's
         * administrator is an owner of every project in it. §8.18.2's floor is
         * "the people holding an administrative role over the project or its
         * organisation", which is this.
         */
        $this->assertSame(2, $outcome->sent);
        Notification::assertSentTo($this->projectOwner, CatalogueNotification::class);
        Notification::assertSentTo($this->organisationOwner, CatalogueNotification::class);
        Notification::assertNotSentTo($this->stranger, CatalogueNotification::class);
    }

    public function test_an_organisation_scoped_event_reaches_the_organisations_owners(): void
    {
        $this->assertSame(
            NotificationAudience::OrganisationOwners,
            NotificationEvent::DomainVerificationFailing->defaultAudience(),
        );

        $outcome = $this->dispatch(NotificationEvent::DomainVerificationFailing, null);

        $this->assertGreaterThanOrEqual(1, $outcome->sent);
        Notification::assertSentTo($this->organisationOwner, CatalogueNotification::class);
    }

    /**
     * 🛑 The failure this rules out is a disclosure, not a missed email
     * (§9.4's `api-028`).
     *
     * A subscriber to every event is the case that matters: before, they
     * would have received a colleague's second factor through the ordinary
     * path, because a subscription replaces the default audience.
     */
    public function test_an_event_about_one_person_cannot_be_dispatched_to_an_organisation(): void
    {
        app(Subscriptions::class)->set(
            userId: $this->organisationOwner->id,
            organisationId: $this->organisation->id,
            event: null,
            channel: NotificationChannel::Mail,
            digest: DigestCadence::Immediate,
        );

        foreach (NotificationEvent::cases() as $event) {
            if ($event->defaultAudience() !== NotificationAudience::Subject) {
                continue;
            }

            try {
                $this->dispatch($event, null);
                $this->fail("{$event->value} was dispatched to an organisation");
            } catch (\LogicException $refused) {
                $this->assertStringContainsString('has no organisation to tell; use tellSubject()', $refused->getMessage());
            }
        }

        Notification::assertNothingSent();
    }

    public function test_an_event_about_one_person_goes_to_their_address_alone(): void
    {
        app(Notifications::class)->tellSubject(NotificationEvent::MfaEnrolled, $this->stranger->email);

        Notification::assertCount(1);
        Notification::assertSentOnDemand(
            CatalogueNotification::class,
            fn (CatalogueNotification $sent, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === $this->stranger->email,
        );
    }

    /** And the one-person path refuses an event that has an audience. */
    public function test_an_organisation_event_cannot_be_sent_to_one_address(): void
    {
        $this->expectException(\LogicException::class);

        app(Notifications::class)->tellSubject(NotificationEvent::BuildFailed, $this->stranger->email);
    }

    /**
     * 🛑 An explicit row REPLACES the default; it does not add to it.
     *
     * "Your settings are respected except for the ones you did not mention" is
     * indistinguishable from a broken toggle, and it is the bug a preference
     * centre exists to fix.
     */
    public function test_an_expressed_preference_replaces_the_default(): void
    {
        app(Subscriptions::class)->set(
            userId: $this->projectOwner->id,
            organisationId: $this->organisation->id,
            event: NotificationEvent::BuildRecovered,
            channel: NotificationChannel::Mail,
            digest: DigestCadence::Immediate,
        );

        $failed = $this->dispatch(NotificationEvent::BuildFailed, $this->project->id);

        // The default must not survive an expressed preference.
        Notification::assertNotSentTo($this->projectOwner, CatalogueNotification::class);

        /*
         * The organisation's administrator expressed nothing, so the default
         * still reaches them. That asymmetry is the whole point: a preference
         * replaces the default for the person who expressed it and for nobody
         * else.
         */
        $this->assertSame(1, $failed->sent);
        Notification::assertSentTo($this->organisationOwner, CatalogueNotification::class);

        $recovered = $this->dispatch(NotificationEvent::BuildRecovered, $this->project->id);

        $this->assertSame(2, $recovered->sent);
        Notification::assertSentTo($this->projectOwner, CatalogueNotification::class);
    }

    /**
     * 🛑 RM-671 (§8.18.1): a subscription does not outlive the access it was
     * made with. A member whose roles were all revoked went on receiving the
     * organisation's private project and version names.
     */
    public function test_a_subscriber_who_lost_access_is_told_nothing(): void
    {
        app(Subscriptions::class)->set(
            userId: $this->projectOwner->id,
            organisationId: $this->organisation->id,
            event: null,
            channel: NotificationChannel::Mail,
            digest: DigestCadence::Immediate,
        );

        DB::table('role_assignments')->where('subject_id', $this->projectOwner->id)->delete();
        Cache::flush();

        $this->dispatch(NotificationEvent::BuildFailed, $this->project->id);

        Notification::assertNotSentTo($this->projectOwner, CatalogueNotification::class);
        Notification::assertSentTo($this->organisationOwner, CatalogueNotification::class);
    }

    public function test_a_suppressed_address_is_counted_and_not_sent(): void
    {
        foreach ([$this->projectOwner, $this->organisationOwner] as $user) {
            app(Suppressions::class)->record(
                address: $user->email,
                reason: SuppressionReason::Unsubscribed,
            );
        }

        $outcome = $this->dispatch(NotificationEvent::BuildFailed, $this->project->id);

        $this->assertSame(0, $outcome->sent);
        $this->assertSame(2, $outcome->suppressed);
        $this->assertTrue($outcome->reachedNobody());
        Notification::assertNothingSent();
    }

    /** §8.18.4: a deferred cadence stores a fact and sends nothing now. */
    public function test_a_deferred_cadence_queues_a_digest_item_instead_of_sending(): void
    {
        foreach ([$this->projectOwner, $this->organisationOwner] as $user) {
            app(Subscriptions::class)->set(
                userId: $user->id,
                organisationId: $this->organisation->id,
                event: null,
                channel: NotificationChannel::Mail,
                digest: DigestCadence::Daily,
            );
        }

        $outcome = $this->dispatch(NotificationEvent::BuildFailed, $this->project->id);

        $this->assertSame(0, $outcome->sent);
        $this->assertSame(2, $outcome->deferred);
        Notification::assertNothingSent();

        $held = NotificationDigestItem::query()
            ->where('user_id', $this->projectOwner->id)
            ->get();

        $this->assertCount(1, $held);

        $item = $held->first();

        $this->assertNotNull($item);
        $this->assertSame(NotificationEvent::BuildFailed, $item->event);
        $this->assertNull($item->sent_at);
    }

    /**
     * 🛑 Overlapping subscriptions: the most specific row wins, once. A
     * weekly row for every event and an immediate row for this project's
     * build failures sent the failure at once and again in the digest
     * (RM-800, B33-24).
     */
    public function test_the_most_specific_subscription_decides_and_nothing_is_sent_twice(): void
    {
        $subscriptions = app(Subscriptions::class);
        $subscriptions->set(
            userId: $this->projectOwner->id,
            organisationId: $this->organisation->id,
            event: null,
            channel: NotificationChannel::Mail,
            digest: DigestCadence::Weekly,
        );
        $subscriptions->set(
            userId: $this->projectOwner->id,
            organisationId: $this->organisation->id,
            event: NotificationEvent::BuildFailed,
            channel: NotificationChannel::Mail,
            digest: DigestCadence::Immediate,
            projectId: $this->project->id,
        );

        $recipients = app(Notifications::class)->recipientsFor(
            NotificationEvent::BuildFailed,
            $this->organisation->id,
            $this->project->id,
        );

        $mine = array_values(array_filter($recipients, fn (array $pair): bool => $pair[0]->id === $this->projectOwner->id));

        $this->assertCount(1, $mine, 'one person, one channel, one subscription');
        $this->assertSame(DigestCadence::Immediate, $mine[0][1]->digest);

        // And another event still goes weekly, by the wildcard.
        $other = array_filter(
            app(Notifications::class)->recipientsFor(NotificationEvent::BuildRecovered, $this->organisation->id, $this->project->id),
            fn (array $pair): bool => $pair[0]->id === $this->projectOwner->id,
        );
        $this->assertSame([DigestCadence::Weekly], array_map(static fn (array $pair): DigestCadence => $pair[1]->digest, array_values($other)));
    }

    /**
     * 🛑 The suppression gate is asked BEFORE the cadence gate.
     *
     * The other order queues a digest item for an address that has already
     * unsubscribed, and that item is then mailed hours later by a worker that
     * has no idea an unsubscribe ever happened.
     */
    public function test_a_suppressed_address_is_not_even_deferred(): void
    {
        app(Subscriptions::class)->set(
            userId: $this->projectOwner->id,
            organisationId: $this->organisation->id,
            event: null,
            channel: NotificationChannel::Mail,
            digest: DigestCadence::Weekly,
        );

        app(Suppressions::class)->record(
            address: $this->projectOwner->email,
            reason: SuppressionReason::Unsubscribed,
        );

        $outcome = $this->dispatch(NotificationEvent::BuildFailed, $this->project->id);

        $this->assertSame(1, $outcome->suppressed);
        $this->assertSame(0, $outcome->deferred);
        $this->assertSame(
            0,
            NotificationDigestItem::query()->where('user_id', $this->projectOwner->id)->count(),
            'an unsubscribed address must not acquire a digest item that outlives the check',
        );
    }

    /**
     * 🛑 The webhook fan-out does not consult the per-user model at all.
     *
     * §8.19.4's endpoint row IS the subscription. An outage in the mail path
     * — or every recipient unsubscribing — must not stop a chat room being
     * told that a build failed, because the integration is machinery with no
     * mailbox to bounce and no preference centre to visit.
     */
    public function test_the_webhook_fan_out_is_independent_of_every_mail_gate(): void
    {
        /*
         * An endpoint for the event, so the fan-out has somewhere to go:
         * with none, queued was 0 whatever the dispatcher did, and one that
         * skipped webhooks whenever mail was suppressed passed (RM-770, B59-5).
         */
        app(Endpoints::class)->create(
            organisationId: $this->organisation->id,
            url: 'https://hooks.example.com/docup',
            events: [NotificationEvent::BuildFailed->value],
        );

        foreach ([$this->projectOwner, $this->organisationOwner] as $user) {
            app(Suppressions::class)->record(
                address: $user->email,
                reason: SuppressionReason::HardBounce,
            );
        }

        $outcome = $this->dispatch(NotificationEvent::BuildFailed, $this->project->id);

        $this->assertSame(0, $outcome->sent);
        $this->assertSame(2, $outcome->suppressed);
        $this->assertSame(1, $outcome->queued, '🛑 every mailbox suppressed, and the endpoint is still told');
    }

    /** @param array<string, mixed> $data */
    private function dispatch(
        NotificationEvent $event,
        ?string $projectId,
        array $data = [],
    ): DispatchOutcome {
        return app(Notifications::class)->dispatch(
            event: $event,
            organisationId: $this->organisation->id,
            projectId: $projectId,
            data: $data,
        );
    }

    private function user(string $label): User
    {
        return User::query()->create([
            'name' => $label,
            'email' => $label.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);
    }

    private function assign(User $user, Role $role, string $scopeType, string $scopeId): void
    {
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
