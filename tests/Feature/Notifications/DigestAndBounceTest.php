<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\NotificationDigestItem;
use App\Models\NotificationSuppression;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Notifications\DigestCadence;
use App\Notifications\DigestNotification;
use App\Notifications\DispatchOutcome;
use App\Notifications\NotificationChannel;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\Notifications\Subscriptions;
use App\Notifications\SuppressionReason;
use App\Notifications\Suppressions;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\Feature\Access\PolicyLinterTest;
use Tests\TestCase;

/**
 * §8.18.4's digests and bounce handling.
 *
 * 🛑 **The digest's own suppression check is the point of half of these.** An
 * item is queued when the event happens and sent hours or days later; an
 * unsubscribe in between must stop it. A digest that trusted the gate it
 * passed on the way in would be the one email an unsubscribe cannot reach.
 */
final class DigestAndBounceTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Digested',
            'slug' => 'dig-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'dig-'.bin2hex(random_bytes(3)),
            'name' => 'Digested',
            'visibility' => 'public',
        ]);

        $this->owner = User::query()->create([
            'name' => 'Owner',
            'email' => 'dig-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $this->owner->id,
            'role' => Role::ProjectAdmin->value,
            'scope_type' => 'project',
            'scope_id' => $this->project->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(Subscriptions::class)->set(
            userId: $this->owner->id,
            organisationId: $this->organisation->id,
            event: null,
            channel: NotificationChannel::Mail,
            digest: DigestCadence::Daily,
        );
    }

    public function test_a_held_item_is_not_sent_before_its_cadence_has_elapsed(): void
    {
        Notification::fake();

        $this->defer(2);

        $this->assertSame(0, $this->digest('daily', json: true));

        Notification::assertNothingSent();

        $this->assertSame(
            2,
            NotificationDigestItem::query()->whereNull('sent_at')->count(),
            'an item that is not yet due must stay owed, not be drained',
        );
    }

    public function test_one_mail_carries_everything_held_once_the_interval_passes(): void
    {
        Notification::fake();

        $this->defer(3);
        $this->age(25);

        $this->assertSame(0, $this->digest('daily'));

        Notification::assertSentToTimes($this->owner, DigestNotification::class, 1);

        $this->assertSame(
            0,
            NotificationDigestItem::query()->whereNull('sent_at')->count(),
        );
    }

    /**
     * 🛑 The claim is what makes two overlapping ticks safe.
     *
     * A slow SMTP server and a schedule that fires again would otherwise each
     * read the same unsent items and mail the summary twice — and the second
     * copy is indistinguishable from the first to the person reading it.
     */
    public function test_a_second_tick_finds_nothing_to_send(): void
    {
        Notification::fake();

        $this->defer(2);
        $this->age(25);

        $this->assertSame(0, $this->digest('daily'));

        /*
         * Again, and the second run must find nothing left to claim.
         * §8.18.4's schedule runs the worker hourly, so "everything due has
         * already been sent" is the common case rather than the edge one.
         */
        $this->assertSame(0, $this->digest('daily', json: true));

        Notification::assertSentToTimes($this->owner, DigestNotification::class, 1);
    }

    /**
     * 🛑 And the claim itself: another tick takes the items between this
     * one reading them and claiming them, and this one then sends nothing.
     * Two runs one after the other could not show that, so the claim's
     * `whereNull('sent_at')` could be dropped with the test above green
     * (RM-770, B59-10).
     */
    public function test_items_another_tick_claimed_meanwhile_are_not_sent_again(): void
    {
        Notification::fake();

        $this->defer(2);
        $this->age(25);

        $stolen = false;

        DB::connection()->beforeExecuting(static function (string $query) use (&$stolen): void {
            if (! $stolen && str_starts_with(strtolower(ltrim($query)), 'update `notification_digest_items`')) {
                $stolen = true;
                DB::table('notification_digest_items')->whereNull('sent_at')->update(['sent_at' => now()]);
            }
        });

        $this->digest('daily');

        $this->assertTrue($stolen, 'the premise: the other tick claimed them first');
        Notification::assertNothingSent();
    }

    /**
     * 🛑 Items another run took are left to it, and the rest are still sent.
     * The claim returned nothing when it took fewer rows than it read, so an
     * item that fell due between two runs was marked sent and never mailed
     * (RM-802, B25-10).
     */
    public function test_the_items_another_run_did_not_take_are_still_sent(): void
    {
        Notification::fake();

        $this->defer(3);
        $this->age(25);

        $first = NotificationDigestItem::query()->where('user_id', $this->owner->id)->orderBy('id')->firstOrFail();
        $first->forceFill(['sent_at' => now()])->save();

        $this->digest('daily');

        Notification::assertSentTo($this->owner, DigestNotification::class, function (DigestNotification $digest): bool {
            $items = (new \ReflectionProperty($digest, 'items'))->getValue($digest);

            return is_array($items) && count($items) === 2;
        });
        $this->assertSame(0, NotificationDigestItem::query()->where('user_id', $this->owner->id)->whereNull('sent_at')->count());
    }

    public function test_an_unsubscribe_between_the_deferral_and_the_send_stops_the_digest(): void
    {
        Notification::fake();

        $this->defer(2);
        $this->age(25);

        app(Suppressions::class)->record(
            address: $this->owner->email,
            reason: SuppressionReason::Unsubscribed,
        );

        $this->assertSame(0, $this->digest('daily'));

        Notification::assertNothingSent();

        $this->assertSame(
            0,
            NotificationDigestItem::query()->whereNull('sent_at')->count(),
            'a suppressed digest is drained rather than retried for ever',
        );
    }

    /**
     * 🛑 RM-638 (§8.18.4): each held item is checked against its own event.
     * Only the first was: an unsubscribe from the oldest item's event dropped
     * the whole digest, failed builds included, and an unsubscribe from any
     * other event was ignored.
     */
    public function test_an_unsubscribe_from_one_event_drops_only_its_items(): void
    {
        Notification::fake();

        $this->defer(2);
        app(Notifications::class)->dispatch(
            event: NotificationEvent::BuildRecovered,
            organisationId: $this->organisation->id,
            projectId: $this->project->id,
            data: ['project' => $this->project->slug],
        );
        $this->age(25);

        // The oldest items' event.
        app(Suppressions::class)->record(
            address: $this->owner->email,
            reason: SuppressionReason::Unsubscribed,
            event: NotificationEvent::BuildFailed,
        );

        $this->assertSame(0, $this->digest('daily'));

        Notification::assertSentTo($this->owner, DigestNotification::class, function (DigestNotification $digest): bool {
            /** @var list<NotificationDigestItem> $items */
            $items = (new \ReflectionProperty($digest, 'items'))->getValue($digest);
            $events = array_map(static fn (NotificationDigestItem $item): string => $item->event->value, $items);

            $this->assertSame([NotificationEvent::BuildRecovered->value], $events, '🛑 the unsubscribed event was mailed, or the rest was dropped');

            return true;
        });
    }

    /**
     * 🛑 RM-677 (§8.18.4): a mail server that fails one person's digest
     * loses nothing and stops nobody. The failure escaped, so that digest's
     * claimed items were lost and everyone after them went unserved.
     */
    public function test_a_failed_digest_is_kept_and_the_run_goes_on(): void
    {
        $second = User::query()->create(['name' => 'Second', 'email' => 'dig2-'.bin2hex(random_bytes(4)).'@example.test', 'password' => 'x']);
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $second->id,
            'role' => Role::ProjectAdmin->value,
            'scope_type' => 'project',
            'scope_id' => $this->project->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(Subscriptions::class)->set(
            userId: $second->id,
            organisationId: $this->organisation->id,
            event: null,
            channel: NotificationChannel::Mail,
            digest: DigestCadence::Daily,
        );

        $this->defer(1);
        $this->age(25);

        $sentTo = [];
        $failedOnce = false;
        Event::listen(MessageSending::class, static function (MessageSending $sending) use (&$sentTo, &$failedOnce): void {
            if (! $failedOnce) {
                $failedOnce = true;

                throw new TransportException('Connection could not be established with host "mail"');
            }

            foreach ($sending->message->getTo() as $address) {
                $sentTo[] = $address->getAddress();
            }
        });

        $this->assertSame(0, $this->digest('daily'));

        $this->assertCount(1, $sentTo, '🛑 the run stopped at the first failure');
        $this->assertSame(1, NotificationDigestItem::query()->whereNull('sent_at')->count(), '🛑 the failed digest\'s item was lost');
    }

    /** The weekly cadence is the same query with a longer interval. */
    public function test_the_weekly_cadence_waits_a_week(): void
    {
        Notification::fake();

        app(Subscriptions::class)->set(
            userId: $this->owner->id,
            organisationId: $this->organisation->id,
            event: null,
            channel: NotificationChannel::Mail,
            digest: DigestCadence::Weekly,
        );

        $this->defer(1);
        $this->age(25);

        $this->assertSame(0, $this->digest('weekly'));
        Notification::assertNothingSent();

        $this->age(24 * 7 + 1);

        $this->assertSame(0, $this->digest('weekly'));
        Notification::assertSentToTimes($this->owner, DigestNotification::class, 1);
    }

    public function test_the_immediate_cadence_is_refused_as_a_digest(): void
    {
        $this->assertNotSame(0, $this->digest('immediate'));
        $this->assertNotSame(0, $this->digest('fortnightly'));
    }

    // ----------------------------------------------------------------- bounces

    /**
     * 🛑 §8.18.4's bounce handling: a 5xx is permanent and is recorded as one.
     *
     * Before this, the `TransportException` travelled up into whatever was
     * building a project — so a dead mailbox could fail a build — and catching
     * it without recording anything would be §8.18.5's silent failure exactly.
     */
    public function test_a_permanent_smtp_refusal_records_a_hard_bounce_and_does_not_escape(): void
    {
        $this->refuseWith(self::reply('250/251/252', '550 5.1.1 <nobody@example.test>: Recipient address rejected'));

        $outcome = $this->dispatchBuildFailure();

        $this->assertSame(1, $outcome->sent, 'the send is counted; the bounce is a later fact');

        $row = NotificationSuppression::query()->where('address', $this->owner->email)->first();

        $this->assertInstanceOf(NotificationSuppression::class, $row);
        $this->assertSame(SuppressionReason::HardBounce, $row->reason);
        $this->assertNull($row->expires_at, 'a hard bounce does not expire');
    }

    /** A 4xx is the mailbox being full today, not gone. */
    public function test_a_temporary_smtp_refusal_records_a_soft_bounce_that_expires(): void
    {
        $this->refuseWith(self::reply('250/251/252', '452 4.2.2 Mailbox full, try again later'));

        $this->dispatchBuildFailure();

        $row = NotificationSuppression::query()->where('address', $this->owner->email)->first();

        $this->assertInstanceOf(NotificationSuppression::class, $row);
        $this->assertSame(SuppressionReason::SoftBounce, $row->reason);
        $this->assertNotNull($row->expires_at);
        $this->assertTrue($row->expires_at->isFuture());
    }

    /**
     * 🛑 RM-472: only a refused recipient says anything about the recipient.
     *
     * Symfony's own messages, whole, as it writes them.
     *
     * @return array<string, array{\Throwable}>
     */
    public static function failuresThatAreNotTheRecipients(): array
    {
        return [
            'the server is down, on port 587' => [new TransportException('Connection could not be established with host "smtp.example.com:587": stream_socket_client(): Unable to connect to smtp.example.com:587 (Connection refused)')],
            'the server does not answer, on port 587' => [new TransportException('Connection to "smtp.example.com:587" timed out.')],
            'the password is wrong' => [new TransportException('Failed to authenticate on SMTP server with username "docup" using the following authenticators: "LOGIN". Authenticator "LOGIN" returned "Expected response code "235" but got code "535", with message "535 5.7.8 Authentication failed".".', 535)],
            'the sender is refused' => [self::reply('250', '550 5.7.1 Sender not allowed')],
            'the message is refused' => [self::reply('250', '554 5.7.1 Message contains spam')],
            'this server is on a blocklist' => [self::reply('250/251/252', '554 5.7.1 Client host blocked')],
            'this server may not relay' => [self::reply('250/251/252', '550 5.7.1 Relaying denied')],
            'every server of a group is down' => [new TransportException('All transports failed.')],
        ];
    }

    #[DataProvider('failuresThatAreNotTheRecipients')]
    public function test_a_failure_that_is_not_the_recipients_silences_nobody(\Throwable $failure): void
    {
        $channel = \Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('channel')->andReturn($channel);
        $this->refuseWith($failure);

        $this->dispatchBuildFailure();

        $this->assertSame(0, NotificationSuppression::query()->where('address', $this->owner->email)->count());
        $channel->shouldHaveReceived('error')->with('notification.not_sent', \Mockery::type('array'))->once();
    }

    /** RFC 3463: 5.2.x is the mailbox and not the address, so it may come back. */
    public function test_a_full_or_closed_mailbox_is_not_given_up_for_good(): void
    {
        $this->refuseWith(self::reply('250/251/252', '552 5.2.2 Mailbox full'));

        $this->dispatchBuildFailure();

        $this->assertSame(SuppressionReason::SoftBounce, NotificationSuppression::query()->where('address', $this->owner->email)->sole()->reason);
    }

    /** RM-472: an operator can see what bounced, and say that an address works after all. */
    public function test_an_operator_lists_the_bounces_and_clears_one(): void
    {
        $this->refuseWith(self::reply('250/251/252', '550 5.1.1 No such user'));
        $this->dispatchBuildFailure();
        app(Suppressions::class)->record($this->owner->email, SuppressionReason::Complaint);

        $this->assertSame(0, Artisan::call('docup:notifications:bounces', ['--json' => true]));
        $listed = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($listed);
        $this->assertContains([$this->owner->email, 'hard_bounce'], array_map(
            static fn (array $bounce): array => [$bounce['address'], $bounce['reason']],
            $listed['bounces'],
        ));

        $this->assertSame(0, Artisan::call('docup:notifications:bounces', ['--clear' => $this->owner->email]));

        $this->assertSame([SuppressionReason::Complaint], NotificationSuppression::query()->where('address', $this->owner->email)->pluck('reason')->all(), 'a complaint is not an operator’s to withdraw');
        $this->assertSame(1, DB::table('audit_events')->where('action', 'notification.bounce_cleared')->count());
        $this->assertSame(1, Artisan::call('docup:notifications:bounces', ['--clear' => $this->owner->email]), 'nothing left to clear');
    }

    /** The upgrade that frees the addresses an outage silenced. */
    public function test_the_upgrade_forgets_what_was_never_a_bounce(): void
    {
        $suppressions = app(Suppressions::class);
        $suppressions->record('outage@example.test', SuppressionReason::HardBounce, detail: 'Connection could not be established with host "smtp.example.com:587": refused');
        $suppressions->record('gone@example.test', SuppressionReason::HardBounce, detail: self::reply('250/251/252', '550 5.1.1 No such user')->getMessage());
        $suppressions->record('left@example.test', SuppressionReason::Unsubscribed);

        $upgrade = [require database_path('migrations/2026_12_23_080000_forget_bounces_that_were_not_the_recipients.php'), 'up'];
        $this->assertIsCallable($upgrade);
        $upgrade();

        $this->assertSame(['gone@example.test', 'left@example.test'], NotificationSuppression::query()->whereIn('address', ['outage@example.test', 'gone@example.test', 'left@example.test'])->orderBy('address')->pluck('address')->all());
    }

    // ----------------------------------------------------------------- helpers

    /**
     * 🛑 A digest names what each event was about. It said "3 × A build
     * failed" and named no project, so somebody looking after twelve had to
     * open all twelve (RM-800, B33-20).
     */
    public function test_a_digest_names_the_projects_its_items_are_about(): void
    {
        $items = [];

        foreach (['alpha', 'beta', 'alpha'] as $slug) {
            $item = new NotificationDigestItem;
            $item->forceFill(['event' => NotificationEvent::BuildFailed, 'payload' => ['project' => $slug, 'version' => 'v2']]);
            $items[] = $item;
        }

        $html = (string) (new DigestNotification(DigestCadence::Weekly, $items))->toMail($this->owner)->render();

        $this->assertStringContainsString('3 × '.rtrim(NotificationEvent::BuildFailed->describe(), '.').': alpha v2, beta v2.', $html);
    }

    /**
     * 🛑 A suppression's audit event holds a keyed digest of the address,
     * not its plain SHA-256, which anybody could match by guessing the
     * address after the person was erased (RM-800, B07-14).
     */
    public function test_a_suppression_audit_event_holds_no_plain_hash_of_the_address(): void
    {
        $address = 'erased-'.bin2hex(random_bytes(3)).'@example.com';

        $suppression = app(Suppressions::class)->record($address, SuppressionReason::Unsubscribed);

        $payload = (string) DB::table('audit_events')
            ->where('action', 'notification.suppressed')
            ->where('subject_id', $suppression->id)
            ->value('payload');

        $this->assertStringNotContainsString(hash('sha256', $address), $payload);
        $this->assertStringNotContainsString($address, $payload);
        $this->assertStringContainsString('address_digest', $payload);
    }

    private function dispatchBuildFailure(): DispatchOutcome
    {
        app(Subscriptions::class)->set(
            userId: $this->owner->id,
            organisationId: $this->organisation->id,
            event: null,
            channel: NotificationChannel::Mail,
            digest: DigestCadence::Immediate,
        );

        return app(Notifications::class)->dispatch(
            event: NotificationEvent::BuildFailed,
            organisationId: $this->organisation->id,
            projectId: $this->project->id,
        );
    }

    /** Make the mailer refuse, the way an SMTP server does. */
    private function refuseWith(\Throwable $failure): void
    {
        Event::listen(MessageSending::class, static function () use ($failure): void {
            throw $failure;
        });
    }

    /** The exception Symfony makes of a reply it did not expect: `SmtpTransport::assertResponseCode()`. */
    private static function reply(string $expected, string $said): UnexpectedResponseException
    {
        return new UnexpectedResponseException(sprintf('Expected response code "%s" but got code "%s", with message "%s".', $expected, substr($said, 0, 3), $said), (int) $said);
    }

    private function defer(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            app(Notifications::class)->dispatch(
                event: NotificationEvent::BuildFailed,
                organisationId: $this->organisation->id,
                projectId: $this->project->id,
                data: ['project' => $this->project->slug],
            );
        }
    }

    /**
     * Run the digest worker and answer its exit code.
     *
     * 🛑 `Artisan::call()` rather than `$this->artisan()`, because the latter
     * is typed `PendingCommand|int` and Larastan refuses a method call on the
     * union — §9.4 runs level 8 repo-wide, and a suppressed error in a test is
     * a suppressed error. The convention is
     * {@see PolicyLinterTest}'s.
     */
    private function digest(string $cadence = 'daily', bool $json = false): int
    {
        return Artisan::call('docup:notifications:digest', array_filter([
            '--cadence' => $cadence,
            '--json' => $json,
        ]));
    }

    /** Backdate every held item, rather than travelling the test's clock. */
    private function age(int $hours): void
    {
        DB::table('notification_digest_items')
            ->whereNull('sent_at')
            ->update(['created_at' => now()->subHours($hours)]);
    }
}
