<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\NotificationSuppression;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Notifications\AttachUnsubscribeHeader;
use App\Notifications\DigestCadence;
use App\Notifications\NotificationChannel;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\Notifications\Subscriptions;
use App\Notifications\SuppressionReason;
use App\Notifications\Suppressions;
use App\Notifications\UnsubscribeLinks;
use App\Support\Uuid;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Message;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * §8.18.4's unsubscribe handling, end to end.
 *
 * 🛑 **The link must work with no session.** The person following it is in a
 * mail client, often on another device, and frequently because they want
 * nothing more to do with this installation. An unsubscribe that redirects to
 * a login is an unsubscribe that becomes a spam report, and a spam report
 * costs the installation's domain its deliverability for everybody.
 */
final class UnsubscribeTest extends TestCase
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
            'name' => 'Unsubscribing',
            'slug' => 'unsub-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'unsub-'.bin2hex(random_bytes(3)),
            'name' => 'Unsubscribing',
            'visibility' => 'public',
        ]);

        $this->owner = User::query()->create([
            'name' => 'Owner',
            'email' => 'unsub-'.bin2hex(random_bytes(4)).'@example.test',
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
    }

    /**
     * 🛑 RM-630 (§8.18.4, RFC 8058): opening the link only shows a page. A
     * mail gateway fetches every URL in a message before delivery, and a GET
     * that acted unsubscribed the person for good. The page's button posts
     * to the same signed address, and that POST is what records the stop.
     */
    public function test_opening_the_link_shows_a_page_and_records_nothing(): void
    {
        $link = UnsubscribeLinks::for($this->owner, NotificationEvent::BuildRecovered);

        $this->withoutVite()->get($link)
            ->assertOk()
            ->assertInertia(static fn ($page) => $page->component('Auth/Unsubscribe')->where('done', false)->where('action', $link));

        $this->assertDatabaseMissing('notification_suppressions', ['address' => $this->owner->email]);

        $this->withoutVite()->post($link)
            ->assertOk()
            ->assertInertia(static fn ($page) => $page->component('Auth/Unsubscribe')->where('done', true));

        $this->assertDatabaseHas('notification_suppressions', ['address' => $this->owner->email]);
    }

    /** A mailbox provider's one-click POST (RFC 8058) is answered as an API, whatever it accepts. */
    public function test_a_one_click_post_records_the_stop(): void
    {
        $this->post(UnsubscribeLinks::for($this->owner), ['List-Unsubscribe' => 'One-Click'])
            ->assertOk()
            ->assertJsonPath('unsubscribed', true);
    }

    public function test_a_signed_link_records_the_stop_and_the_next_dispatch_is_suppressed(): void
    {
        $this->postJson(UnsubscribeLinks::for($this->owner))
            ->assertOk()
            ->assertJsonPath('unsubscribed', true)
            ->assertJsonPath('scope', 'all_notifications');

        $this->assertDatabaseHas('notification_suppressions', [
            'address' => $this->owner->email,
            'reason' => SuppressionReason::Unsubscribed->value,
        ]);

        $outcome = app(Notifications::class)->dispatch(
            event: NotificationEvent::BuildFailed,
            organisationId: $this->organisation->id,
            projectId: $this->project->id,
        );

        $this->assertSame(0, $outcome->sent);
        $this->assertSame(1, $outcome->suppressed);
    }

    /**
     * 🛑 RFC 8058's one-click: a mail provider POSTs with no CSRF token, and
     * the POST must act (RM-170, S1-03).
     *
     * Laravel's CSRF middleware passes every request while unit tests run, so
     * this test used to pass whether or not the route was exempt. Here the
     * check is enforced, and a POST route that keeps it is refused 419 under
     * the same binding: the control that shows the check really ran.
     */
    public function test_the_one_click_post_records_the_stop_without_a_csrf_token(): void
    {
        $this->app->bind(PreventRequestForgery::class, static fn ($app): PreventRequestForgery => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        $this->post(route('reader.password.store'))->assertStatus(419);

        $this->post(UnsubscribeLinks::for($this->owner))->assertOk();

        $this->assertSame(
            1,
            NotificationSuppression::query()->where('address', $this->owner->email)->count(),
        );
    }

    public function test_an_unsigned_link_is_refused(): void
    {
        $this->postJson(route('notifications.unsubscribe', ['user' => (string) $this->owner->uuid]))
            ->assertForbidden();

        $this->assertDatabaseMissing('notification_suppressions', [
            'address' => $this->owner->email,
        ]);
    }

    /**
     * 🛑 A tampered link must not unsubscribe somebody else.
     *
     * The identifier is in the URL and the signature covers the whole URL, so
     * swapping one user's id for another's invalidates it. Without that, any
     * unsubscribe link in any mailbox would be a tool for silencing every
     * other account's notifications.
     */
    public function test_a_tampered_link_cannot_unsubscribe_another_account(): void
    {
        $victim = User::query()->create([
            'name' => 'Victim',
            'email' => 'victim-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        $signed = UnsubscribeLinks::for($this->owner);
        $tampered = str_replace((string) $this->owner->uuid, (string) $victim->uuid, $signed);

        $this->assertNotSame($signed, $tampered);

        $this->postJson($tampered)->assertForbidden();

        $this->assertDatabaseMissing('notification_suppressions', ['address' => $victim->email]);
    }

    public function test_a_link_can_stop_one_event_rather_than_everything(): void
    {
        $this->postJson(UnsubscribeLinks::for($this->owner, NotificationEvent::BuildRecovered))
            ->assertOk()
            ->assertJsonPath('scope', 'one_event')
            ->assertJsonPath('event', 'build.recovered');

        $failed = app(Notifications::class)->dispatch(
            event: NotificationEvent::BuildFailed,
            organisationId: $this->organisation->id,
            projectId: $this->project->id,
        );

        $this->assertSame(1, $failed->sent, 'a narrowed stop must not silence the rest');

        $recovered = app(Notifications::class)->dispatch(
            event: NotificationEvent::BuildRecovered,
            organisationId: $this->organisation->id,
            projectId: $this->project->id,
        );

        $this->assertSame(1, $recovered->suppressed);
    }

    public function test_an_unknown_account_is_the_same_404_as_a_malformed_identifier(): void
    {
        $gone = User::query()->create([
            'name' => 'Gone',
            'email' => 'gone-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        $link = UnsubscribeLinks::for($gone);

        $gone->delete();

        $this->postJson($link)->assertNotFound();
    }

    /** §8.18.4's resubscribe half, and what it deliberately cannot undo. */
    /**
     * 🛑 RM-631 (§8.18.4): subscribing to an event's mail again withdraws
     * the unsubscribe that would drop it. Nothing called resume(), so the
     * API showed a subscription whose every message was suppressed. An
     * all-events unsubscribe is narrowed to the other events, and a hard
     * bounce still blocks.
     */
    public function test_subscribing_again_withdraws_the_unsubscribe(): void
    {
        $this->postJson(UnsubscribeLinks::for($this->owner))->assertOk();

        app(Subscriptions::class)->set(
            userId: $this->owner->id,
            organisationId: $this->organisation->id,
            event: NotificationEvent::BuildFailed,
            channel: NotificationChannel::Mail,
            digest: DigestCadence::Immediate,
        );

        $failed = app(Notifications::class)->dispatch(
            event: NotificationEvent::BuildFailed,
            organisationId: $this->organisation->id,
            projectId: $this->project->id,
        );
        $this->assertSame(0, $failed->suppressed, '🛑 the event subscribed to again is still dropped');

        // The all-events stop is narrowed to the others, not lifted.
        $this->assertDatabaseHas('notification_suppressions', [
            'address' => $this->owner->email,
            'event' => NotificationEvent::BuildRecovered->value,
            'reason' => SuppressionReason::Unsubscribed->value,
        ]);
        $this->assertDatabaseMissing('notification_suppressions', ['address' => $this->owner->email, 'event' => null]);
        $this->assertDatabaseMissing('notification_suppressions', [
            'address' => $this->owner->email,
            'event' => NotificationEvent::BuildFailed->value,
        ]);

        app(Suppressions::class)->record($this->owner->email, SuppressionReason::HardBounce);
        $bounced = app(Notifications::class)->dispatch(
            event: NotificationEvent::BuildFailed,
            organisationId: $this->organisation->id,
            projectId: $this->project->id,
        );
        $this->assertGreaterThan(0, $bounced->suppressed, 'a bounce is not the person\'s to withdraw');
    }

    public function test_a_hard_bounce_cannot_be_withdrawn_by_resuming(): void
    {
        $suppressions = app(Suppressions::class);

        $suppressions->record($this->owner->email, SuppressionReason::Unsubscribed);
        $suppressions->record($this->owner->email, SuppressionReason::HardBounce);

        $this->assertSame(1, $suppressions->resume($this->owner->email));

        $outcome = app(Notifications::class)->dispatch(
            event: NotificationEvent::BuildFailed,
            organisationId: $this->organisation->id,
            projectId: $this->project->id,
        );

        $this->assertSame(
            1,
            $outcome->suppressed,
            'the hard bounce is the receiving side\'s statement and the sender cannot clear it',
        );
    }

    /**
     * 🛑 Every notification this subsystem sends carries the headers.
     *
     * A header added in one mailable is a header the other five forget, and
     * the one that forgets is the one a provider files as bulk mail.
     */
    public function test_a_notification_mail_carries_the_rfc_8058_headers(): void
    {
        $seen = [];

        /*
         * Registered after the provider's listener, so it observes the headers
         * that listener added. Asserting on the Symfony message rather than on
         * a mailable, because a notification never builds one — which is
         * exactly why the header could not live in a mailable's constructor.
         */
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$seen): void {
            $headers = $event->message->getHeaders();

            $seen[] = [
                'unsubscribe' => $headers->get('List-Unsubscribe')?->getBodyAsString(),
                'post' => $headers->get('List-Unsubscribe-Post')?->getBodyAsString(),
            ];
        });

        app(Notifications::class)->dispatch(
            event: NotificationEvent::BuildFailed,
            organisationId: $this->organisation->id,
            projectId: $this->project->id,
        );

        $this->assertNotSame([], $seen, 'the build-failure mail must actually have been sent');

        foreach ($seen as $headers) {
            $this->assertIsString($headers['unsubscribe']);
            $this->assertStringContainsString('notifications/unsubscribe', $headers['unsubscribe']);
            $this->assertStringContainsString('signature=', $headers['unsubscribe']);
            $this->assertSame('List-Unsubscribe=One-Click', $headers['post']);

            /*
             * 🛑 The address is not in the link. A URL carrying an email
             * address ends up in a referrer, a proxy log and a terminal
             * history; the user's own identifier is what the link names.
             */
            $this->assertStringNotContainsString($this->owner->email, $headers['unsubscribe']);
        }
    }

    /**
     * 🛑 Transactional mail must NOT advertise an unsubscribe.
     *
     * A password reset is not sent through {@see Notifications} and cannot be
     * stopped by a suppression, so a header offering to stop it would be a
     * header that lies about what the link does.
     */
    public function test_mail_sent_outside_the_subsystem_carries_no_unsubscribe_header(): void
    {
        $seen = [];

        Event::listen(MessageSending::class, function (MessageSending $event) use (&$seen): void {
            $seen[] = $event->message->getHeaders()->has('List-Unsubscribe');
        });

        Mail::raw('A transactional message.', function (Message $message): void {
            $message->to($this->owner->email)->subject('Reset your password');
        });

        $this->assertSame([false], $seen);
    }

    /**
     * 🛑 The premise {@see AttachUnsubscribeHeader} rests on, asserted.
     *
     * The listener is scoped by a static set around a synchronous send. A
     * notification implementing `ShouldQueue` would run in another process
     * with that static unset, and would lose its headers silently — so the
     * assumption is a test rather than a comment.
     */
    public function test_no_notification_in_the_subsystem_is_queued(): void
    {
        $queued = [];

        foreach (glob(base_path('app/Notifications/*.php')) ?: [] as $file) {
            $class = 'App\\Notifications\\'.basename($file, '.php');

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new \ReflectionClass($class);

            if (! $reflection->isSubclassOf(BaseNotification::class)) {
                continue;
            }

            if ($reflection->implementsInterface(ShouldQueue::class)) {
                $queued[] = $class;
            }
        }

        $this->assertSame(
            [],
            $queued,
            'AttachUnsubscribeHeader scopes itself with a static around a synchronous send; '
            .'a queued notification would run elsewhere and lose its List-Unsubscribe header',
        );

        $this->assertFalse(
            AttachUnsubscribeHeader::active(),
            'the static must not leak out of a send',
        );
    }
}
