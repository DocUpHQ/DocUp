<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Api\RateLimits;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\Scope;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.19.2's documented rate limits and the `Retry-After` on 429.
 *
 * 🛑 **The limits were enforced correctly and documented nowhere.** Four
 * integer literals lived in `AppServiceProvider::defineRateLimiters()`, so a CI
 * script learned its budget by being refused — and the refusal it got was
 * Laravel's `{"message": "Too Many Attempts."}`, prose with no stable
 * identifier to branch on. §8.19.2 asks for "documented rate limits per token
 * and per IP, and `Retry-After` on 429"; two of those three were present.
 *
 * 🛑 **The second test is the one worth keeping.** `bootstrap/app.php` records
 * a regression that already happened once: hoisting the API's middleware into
 * the `web` group's priority list re-sorted `throttle:api` ahead of
 * authentication, the limiter stopped seeing a token, and §8.19.2's per-token
 * limit silently degraded to the anonymous per-IP one. Nothing failed. The only
 * way that is visible from outside is to make more credentialed requests than
 * the anonymous limit allows and insist that none is refused, which is what
 * `RateLimits::ANONYMOUS_PER_MINUTE` being lower than the per-token limit is
 * for.
 *
 * 🛑 **Every test here declares its own limiter key, and that is not
 * tidiness.** `phpunit.xml` sets `CACHE_STORE=array` and says of the block it
 * is in that "the variables below are ones nothing else sets, so they do take
 * effect" — which is not true of this one: the container's environment sets
 * `CACHE_STORE`, and a PHPUnit `<env>` without `force="true"` does not
 * override an environment variable that already exists. So the suite's
 * limiter buckets live in the real cache and survive the test process. The
 * first draft of this file passed on its own and failed on a second run
 * inside the same minute, which is the failure mode §9.4 cares about most: a
 * flaky test on a security requirement is worse than no test, because the
 * next real failure is dismissed as flake.
 *
 * The limiter key for an anonymous caller **is** the address, so each test
 * takes its own and is hermetic by construction rather than by hoping nothing
 * else ran. A collision makes a test fail, never pass.
 */
final class RateLimitTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $operator;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'limits-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $this->operator->id,
            'scope_type' => 'installation',
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->organisation = Organisation::query()->create([
            'slug' => 'limits-'.bin2hex(random_bytes(4)),
            'name' => 'Limit Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 The anonymous limit, refused with a stable identifier and a
     * `Retry-After`.
     *
     * The loop is driven from the constant, which is what ties the **published**
     * number to the **enforced** one: a change to `RateLimits` that the limiter
     * did not pick up makes this test refuse too early or never, so the two
     * cannot drift while this passes.
     *
     * §8.5.22's build endpoints are the probe because they are the only `api/v3`
     * routes that accept no credential — everything else answers 401 before the
     * throttle, so the anonymous limit would be unreachable through them.
     */
    public function test_an_anonymous_caller_is_refused_with_an_identifier_and_a_retry_after(): void
    {
        $this->fromItsOwnAddress();

        $path = '/api/v3/builds/'.Uuid::toText(Uuid::v7());

        for ($attempt = 1; $attempt <= RateLimits::ANONYMOUS_PER_MINUTE; $attempt++) {
            $this->assertNotSame(
                429,
                $this->getJson($path)->getStatusCode(),
                'request '.$attempt.' was refused below the published anonymous limit',
            );
        }

        $refused = $this->getJson($path);

        $refused->assertStatus(429)->assertJsonPath('error', RateLimits::REFUSAL);

        /*
         * 🛑 The header, not just the body. It is the whole of what makes a 429
         * actionable, and the handler carries the framework's headers through
         * rather than rebuilding the response — a hand-built body that dropped
         * this would pass every assertion about its shape and leave a caller
         * guessing, which is a retry storm against an installation that is
         * already refusing.
         */
        $this->assertNotNull($refused->headers->get('Retry-After'));
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
    }

    /**
     * 🛑 A refused credential is limited too, before the lookup it costs.
     * The 401 answered ahead of `throttle:api`, so a random bearer was never
     * counted by any limit (RM-808, B24-2). A valid token from another
     * address is not held by it.
     */
    public function test_refused_credentials_are_limited_per_address(): void
    {
        config(['docup.limits.api_refused' => '5']);
        $this->fromItsOwnAddress();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withToken('docup_pat_'.bin2hex(random_bytes(16)))->getJson('/api/v3')->assertStatus(401);
        }

        $refused = $this->withToken('docup_pat_'.bin2hex(random_bytes(16)))->getJson('/api/v3');
        $refused->assertStatus(429)->assertJsonPath('error', RateLimits::REFUSAL);
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));

        $this->flushHeaders();
        $this->withoutToken();
        $this->getJson('/api/v3/projects')->assertStatus(429);

        $valid = $this->mintFor([Capability::OrganisationView]);
        $this->fromItsOwnAddress();
        $this->withToken($valid)->getJson('/api/v3')->assertOk();
    }

    /**
     * 🛑 A credentialed caller is limited per **token**, not as an anonymous
     * one — which is the assertion that catches the middleware-ordering
     * regression `bootstrap/app.php` records.
     */
    public function test_a_credentialed_caller_is_limited_per_token_and_not_as_anonymous(): void
    {
        $this->assertGreaterThan(
            RateLimits::ANONYMOUS_PER_MINUTE,
            RateLimits::PER_TOKEN_PER_MINUTE,
            'the per-token limit must exceed the anonymous one or this test proves nothing',
        );

        $this->fromItsOwnAddress();

        $plaintext = $this->mintFor([Capability::OrganisationView]);

        for ($attempt = 1; $attempt <= RateLimits::ANONYMOUS_PER_MINUTE + 1; $attempt++) {
            $this->withToken($plaintext)
                ->getJson('/api/v3')
                ->assertOk();
        }
    }

    /**
     * 🛑 §8.19.2's per-token limit, driven to its refusal (RM-769, B50-4): the
     * test above shows only that a token outlasts the anonymous limit, so
     * replacing the token branch with no limit at all passed.
     */
    public function test_a_token_is_refused_past_its_own_limit(): void
    {
        $this->fromItsOwnAddress();
        $plaintext = $this->mintFor([Capability::OrganisationView]);

        for ($attempt = 1; $attempt <= RateLimits::PER_TOKEN_PER_MINUTE; $attempt++) {
            $this->withToken($plaintext)->getJson('/api/v3')->assertOk();
        }

        $refused = $this->withToken($plaintext)->getJson('/api/v3');

        $refused->assertStatus(429);
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
    }

    /**
     * 🛑 And the per-address backstop: several tokens from one address, each
     * under its own limit, together reach the address's, and the next
     * request is refused whatever token it carries (RM-769, B50-4).
     */
    public function test_many_tokens_from_one_address_meet_the_address_backstop(): void
    {
        $this->fromItsOwnAddress();

        $perToken = RateLimits::PER_TOKEN_PER_MINUTE - 20;
        $tokens = (int) ceil(RateLimits::PER_ADDRESS_PER_MINUTE / $perToken);
        $sent = 0;

        for ($t = 0; $t < $tokens && $sent < RateLimits::PER_ADDRESS_PER_MINUTE; $t++) {
            $plaintext = $this->mintFor([Capability::OrganisationView]);

            for ($i = 0; $i < $perToken && $sent < RateLimits::PER_ADDRESS_PER_MINUTE; $i++, $sent++) {
                $this->withToken($plaintext)->getJson('/api/v3')->assertOk();
            }
        }

        $fresh = $this->mintFor([Capability::OrganisationView]);
        $refused = $this->withToken($fresh)->getJson('/api/v3');

        $refused->assertStatus(429);
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
    }

    /**
     * The limits are published, and so is the credential's own description.
     *
     * The equality with `RateLimits::published()` is deliberately the weak half
     * of this file — it compares a value with itself. The strong half is the
     * test above, which drives a real refusal from the same constant.
     */
    public function test_the_discovery_document_publishes_the_limits_and_the_credential(): void
    {
        $plaintext = $this->mintFor([Capability::OrganisationView]);

        $body = $this->withToken($plaintext)->getJson('/api/v3')->assertOk()->json();

        $this->assertIsArray($body);
        $this->assertSame('v3', $body['version']);
        $this->assertSame(RateLimits::published(), $body['rate_limits']);
        $this->assertSame(RateLimits::REFUSAL, $body['rate_limits']['error']);
        $this->assertSame('Retry-After', $body['rate_limits']['retry_after_header']);

        $this->assertIsArray($body['token']);
        $this->assertSame([Capability::OrganisationView->value], $body['token']['capabilities']);
        $this->assertArrayNotHasKey('token_hash', $body['token']);
        $this->assertArrayNotHasKey('token_hash_prefix', $body['token']);
    }

    /**
     * 🛑 No capability is required, and a token narrowed to one project may
     * still read its own description.
     *
     * The reason is the operator's: a `token.can:` here would refuse the
     * credential a description of itself, so whoever is debugging why their
     * narrow token fails would be refused the answer by the same narrowness.
     * Anonymous callers still get nothing — the credential is required.
     */
    public function test_the_document_needs_a_credential_and_no_capability(): void
    {
        $this->getJson('/api/v3')->assertUnauthorized();

        $this->context->for($this->organisation->id);

        [, $narrow] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'Narrow',
            capabilities: [Capability::ProjectView],
            scope: Scope::Project,
            scopeId: Uuid::v7(),
        );

        $this->context->forget();

        $this->withToken((string) $narrow)
            ->getJson('/api/v3')
            ->assertOk()
            ->assertJsonPath('token.scope', 'project');
    }

    /**
     * Give this test its own client address, which is its own limiter key.
     *
     * 🛑 The per-address backstop is shared by every anonymous caller, so a
     * test that used the default `127.0.0.1` would consume a bucket that
     * `BuildLogApiTest` and the next run of this file also draw on — and the
     * refusal would arrive on a request number nobody could predict.
     */
    private function fromItsOwnAddress(): void
    {
        $this->withServerVariables([
            'REMOTE_ADDR' => '10.'.random_int(1, 254).'.'.random_int(1, 254).'.'.random_int(1, 254),
        ]);
    }

    /**
     * @param  list<Capability>  $capabilities
     */
    private function mintFor(array $capabilities): string
    {
        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'limits-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
