<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests;

use App\Auth\SessionStamps;
use App\Domains\AgreeingResolvers;
use App\Egress\PinnedCurlTransport;
use App\Egress\Transport;
use App\Listeners\StampAuthenticatedSession;
use App\Previews\PreviewAnnouncer;
use App\Search\Jobs\IndexPublishedProject;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Session;
use Tests\Support\FakeDnsRecords;
use Tests\Support\FakeTransport;
use Tests\Support\RefusingTransport;

abstract class TestCase extends BaseTestCase
{
    /** The transport bound in {@see self::setUp()}, kept so tearDown() can read what it refused. */
    private ?RefusingTransport $refusing = null;

    /** Whether this test means to have a request refused, and checks it itself. */
    private bool $refusedEgressExpected = false;

    /**
     * 🛑 No test makes a real outbound request unless it says so.
     *
     * §8.20.5 made this necessary. Before it, nothing in a request path
     * called a provider's API, so an unfaked {@see Transport} was harmless;
     * {@see PreviewAnnouncer} now posts a status check on
     * every delivery, and a fixture that attached a credential would have CI
     * calling `api.github.com` with a token.
     *
     * It must fail loudly rather than return an error, because §8.20.5
     * requires the announcer to swallow everything: a real call that failed
     * would be swallowed too, the test would pass, and the suite would be
     * making unannounced outbound requests with nothing to say so.
     *
     * A test that exercises egress replaces this with
     * {@see FakeTransport}.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->refusing = new RefusingTransport;
        $this->app->instance(Transport::class, $this->refusing);

        /*
         * And no real DNS-over-HTTPS lookup: the doctor's hostname checks
         * asked the configured public resolvers through the refusing
         * transport, the refusal was swallowed, and they reported the
         * resolvers unreachable. That is what these answer, by name, without
         * the request. A test about DNS binds resolvers of its own (RM-774,
         * found by RM-773's guard).
         */
        $this->app->instance(AgreeingResolvers::class, new AgreeingResolvers([
            (new FakeDnsRecords('test-a'))->down(),
            (new FakeDnsRecords('test-b'))->down(),
        ]));

        /*
         * §8.16.5: a publish asks for an indexing pass. On the `sync` queue it
         * would run inside every test that publishes, before the test has set
         * up what it is about to index. `IndexAfterPublishTest` runs it.
         */
        Bus::fake([IndexPublishedProject::class]);
    }

    /**
     * 🛑 A request refused by {@see RefusingTransport} fails the test, even
     * when the code under test caught the exception: §8.20.5's announcer
     * swallows every error, so the exception alone never reached a test
     * (RM-773, B72-2).
     */
    protected function tearDown(): void
    {
        $attempted = $this->refusing->attempted ?? [];
        $this->refusing = null;

        if (! $this->refusedEgressExpected && $attempted !== []) {
            parent::tearDown();

            $this->fail('the test made an outbound request nothing had faked, and something swallowed the refusal: '.implode(', ', $attempted));
        }

        parent::tearDown();
    }

    /** For a test whose subject is the refusal itself. */
    protected function expectRefusedEgress(): void
    {
        $this->refusedEgressExpected = true;
    }

    /**
     * Opt this test back into the real network.
     *
     * 🛑 For the handful of tests whose subject **is** a real fetch — the
     * end-to-end build of a public repository, and the fragment reuse that
     * builds it twice. Those are gated on a runner spool existing, so they
     * skip in CI and run on a developer machine with the `runner` service
     * up; the guard in {@see self::setUp()} caught all three of them doing
     * it, which is the guard working rather than the guard being wrong.
     *
     * Explicit and named, so "this test talks to github.com" is a line in
     * the test rather than a property of the suite. `bind()` rather than
     * `instance()`: Laravel drops a stale shared instance when a binding is
     * replaced, so this restores `SourceServiceProvider`'s own resolution
     * instead of guessing at the transport's constructor.
     */
    protected function permitRealEgress(): void
    {
        $this->app->bind(Transport::class, PinnedCurlTransport::class);
    }

    /**
     * Act as a user with a session that looks like a real login.
     *
     * 🛑 Needed because the §8.13.3 and §8.13.5 middleware **fail closed**: an
     * authenticated session with no `authenticated_at` stamp is treated as
     * expired, and one with no `password_confirmed_at` as needing step-up. That
     * is the right behaviour — the alternative is a session that is immortal
     * because something forgot to stamp it — but Laravel's `actingAs()` sets
     * neither, so every feature test would be redirected to the login page.
     *
     * In production the stamps come from {@see StampAuthenticatedSession} on
     * the `Login` event. This mirrors that one listener rather than disabling
     * the middleware, so tests still exercise the real pipeline.
     *
     * The expiry and step-up behaviour is NOT exempted by this: those tests
     * manipulate the stamps directly, which is the only honest way to assert a
     * control that a helper is quietly satisfying for everyone else.
     */
    public function actingAs(Authenticatable $user, $guard = null): static
    {
        parent::actingAs($user, $guard);

        $this->withSession(SessionStamps::fresh());

        /*
         * And without the password hash `AuthenticateSession` (RM-105) keeps
         * for the account signed in before. A real sign-in follows a sign-out,
         * which invalidates the session; a test that switches people with a
         * second `actingAs()` keeps it, and the new person would be signed out
         * on their first request for not having the old person's password.
         *
         * After `withSession()`, not before: starting the session reloads what
         * the previous request saved, hash included, over anything forgotten
         * earlier.
         */
        foreach (array_keys((array) config('auth.guards')) as $name) {
            // The facade, not `$this->app['session']`: Larastan types the
            // manager's forwarded call by building the encrypted store, and CI
            // analyses with no application key.
            Session::forget('password_hash_'.$name);
        }

        return $this;
    }
}
