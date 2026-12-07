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
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;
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
        $this->refuseWith('550 5.1.1 <nobody@example.test>: Recipient address rejected');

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
        $this->refuseWith('452 4.2.2 Mailbox full, try again later');

        $this->dispatchBuildFailure();

        $row = NotificationSuppression::query()->where('address', $this->owner->email)->first();

        $this->assertInstanceOf(NotificationSuppression::class, $row);
        $this->assertSame(SuppressionReason::SoftBounce, $row->reason);
        $this->assertNotNull($row->expires_at);
        $this->assertTrue($row->expires_at->isFuture());
    }

    /**
     * 🛑 An unrecognisable reply is treated as temporary.
     *
     * The permanent/temporary split is a string match on the server's own
     * sentence because Symfony reports no structured code. Getting it wrong in
     * the safe direction forgets a mailbox for the soft-bounce window; getting
     * it wrong the other way abandons a working address for ever.
     */
    public function test_an_unreadable_refusal_is_treated_as_temporary(): void
    {
        $this->refuseWith('Connection could not be established with host');

        $this->dispatchBuildFailure();

        $row = NotificationSuppression::query()->where('address', $this->owner->email)->first();

        $this->assertInstanceOf(NotificationSuppression::class, $row);
        $this->assertSame(SuppressionReason::SoftBounce, $row->reason);
    }

    // ----------------------------------------------------------------- helpers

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
    private function refuseWith(string $reply): void
    {
        Event::listen(MessageSending::class, static function () use ($reply): void {
            throw new TransportException($reply);
        });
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
