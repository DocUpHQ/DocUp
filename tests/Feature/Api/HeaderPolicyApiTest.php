<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Domains\HeaderAllowlist;
use App\Domains\HeaderPolicies;
use App\Models\HttpHeaderPolicy;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.10.22's per-domain response headers (§8.19.1).
 *
 * 🛑 **This endpoint is the first thing in the application that can store a
 * header**, which is what makes these the first real tests of §8.10.22's
 * rules. Phase 18 wrote the allowlist and its byte-identical proxy twin;
 * `HeaderAllowlist::assertUsable()` had no caller, so the refusal it
 * implements had never been exercised against a request.
 *
 * Two of the tests below are about a response the reader's browser trusts,
 * not about validation. A value carrying CR LF is response splitting — the
 * writer appends headers and a body of their own to a response served from
 * the organisation's hostname. And a header in §8.9.8's preserved set is a
 * caching or authorisation decision rather than a decoration: an operator who
 * could set `Cache-Control` on a domain could make a private project's pages
 * publicly cacheable, which §9.3.2 forbids without exception.
 */
final class HeaderPolicyApiTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'headers-'.bin2hex(random_bytes(4)).'@example.test',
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

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 Response splitting, refused at the write. The edge is not the place
     * to discover this: by then the bytes are in a response.
     */
    public function test_a_value_carrying_a_newline_is_refused(): void
    {
        [, $token, $domain] = $this->domainOf();

        foreach (["default-src 'self'\r\nSet-Cookie: a=b", "x\nX-Evil: 1", "x\x00y", "x\x7Fy"] as $splitting) {
            $this->withToken($token)
                ->putJson('/api/v3/domains/'.$domain.'/header-policies/content-security-policy', [
                    'value' => $splitting,
                ])
                ->assertStatus(422)
                ->assertJsonPath('error', 'domain.header_value_unsafe');
        }

        $this->assertSame(0, HttpHeaderPolicy::query()->count(), 'nothing was stored');
    }

    /**
     * 🛑 §8.9.8's preserved headers are not decorations. `Cache-Control` on a
     * domain is §9.3.2's rule, overridden — and §9.3.2 has no exception.
     */
    public function test_a_header_that_carries_a_serving_decision_is_refused(): void
    {
        [, $token, $domain] = $this->domainOf();

        /*
         * Driven from the declared list rather than a hand-picked five, which
         * is the only form of this test that keeps working: a header added to
         * `SERVING_DECISIONS` later is covered here the moment it is added,
         * without anybody remembering to extend this loop.
         */
        $this->assertNotSame([], HeaderAllowlist::SERVING_DECISIONS);

        foreach (HeaderAllowlist::SERVING_DECISIONS as $decision) {
            $this->withToken($token)
                ->putJson('/api/v3/domains/'.$domain.'/header-policies/'.$decision, [
                    'value' => 'public, max-age=31536000',
                ])
                ->assertStatus(422)
                ->assertJsonPath('error', 'domain.header_not_allowed');
        }

        $this->assertSame(0, HttpHeaderPolicy::query()->count(), 'nothing was stored');

        /*
         * 🛑 And the structural reason, asserted rather than assumed. Phase 18
         * wrote this predicate and nothing could exercise it; the endpoint is
         * what makes the two lists' separation observable. §8.9.8's preserved
         * set is deliberately *not* the comparison — `Content-Security-Policy`
         * is in both, and {@see HeaderAllowlist::SERVING_DECISIONS} records
         * why: a per-domain CSP replacing DocUp's default is the feature.
         */
        $this->assertSame(
            [],
            HeaderAllowlist::assertDisjointFromHandoff(),
            '🛑 §8.10.22 may never permit a header the serving path decides',
        );
    }

    /**
     * The permitted set is published, so a client builds a form from it rather
     * than discovering it one 422 at a time.
     */
    public function test_the_permitted_names_and_the_caps_are_published(): void
    {
        [, $token, $domain] = $this->domainOf();

        $body = $this->withToken($token)
            ->getJson('/api/v3/domains/'.$domain.'/header-policies')
            ->assertOk()
            ->json();

        $this->assertIsArray($body);
        $this->assertSame([], $body['data']);
        $this->assertSame(HeaderAllowlist::NAMES, $body['permitted_names']);
        $this->assertSame(HeaderPolicies::MAX_VALUE_BYTES, $body['limits']['max_value_bytes']);
        $this->assertSame(HeaderPolicies::MAX_DOMAIN_BYTES, $body['limits']['max_domain_bytes']);

        /*
         * 🛑 The honest field. An operator who sets a CSP and gets a 200 has
         * no other way to learn that no response carries it yet — see
         * `HeaderPolicies::EMITTED_AT_EDGE`. When emission lands, this
         * assertion is what forces the flag to move with it.
         */
        $this->assertFalse($body['emitted_at_edge']);
    }

    /**
     * 🛑 One policy per header per domain, whatever case the client sends. Two
     * rows for one field name would be two policies with the edge choosing.
     */
    public function test_the_same_header_in_two_cases_is_one_policy(): void
    {
        [, $token, $domain] = $this->domainOf();

        $this->withToken($token)
            ->putJson('/api/v3/domains/'.$domain.'/header-policies/X-Frame-Options', ['value' => 'DENY'])
            ->assertOk()
            ->assertJsonPath('data.name', 'x-frame-options')
            ->assertJsonPath('data.value', 'DENY')
            ->assertJsonPath('data.emitted_at_edge', false);

        $this->withToken($token)
            ->putJson('/api/v3/domains/'.$domain.'/header-policies/x-frame-options', ['value' => 'SAMEORIGIN'])
            ->assertOk()
            ->assertJsonPath('data.value', 'SAMEORIGIN');

        $this->assertSame(1, HttpHeaderPolicy::query()->count(), 'one row, updated twice');

        $listed = $this->withToken($token)
            ->getJson('/api/v3/domains/'.$domain.'/header-policies')
            ->assertOk()
            ->json('data');

        $this->assertIsArray($listed);
        $this->assertCount(1, $listed);

        $this->withToken($token)
            ->deleteJson('/api/v3/domains/'.$domain.'/header-policies/X-Frame-Options')
            ->assertNoContent();

        $this->assertSame(0, HttpHeaderPolicy::query()->count());
    }

    /**
     * The per-domain budget, because a header block the edge cannot fit is a
     * `502` rather than a refusal.
     */
    public function test_the_domain_budget_is_enforced_over_the_other_headers(): void
    {
        [, $token, $domain] = $this->domainOf();

        $long = str_repeat('a', HeaderPolicies::MAX_VALUE_BYTES);

        // Three at the per-header cap is 6144 bytes plus their names, which
        // fits; a fourth at the cap does not.
        foreach (['content-security-policy', 'permissions-policy', 'referrer-policy'] as $name) {
            $this->withToken($token)
                ->putJson('/api/v3/domains/'.$domain.'/header-policies/'.$name, ['value' => $long])
                ->assertOk();
        }

        $this->withToken($token)
            ->putJson('/api/v3/domains/'.$domain.'/header-policies/report-to', ['value' => $long])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain.header_budget_exceeded');

        // A short fourth header still fits, so the refusal was the budget and
        // not the header.
        $this->withToken($token)
            ->putJson('/api/v3/domains/'.$domain.'/header-policies/report-to', ['value' => '{"group":"csp"}'])
            ->assertOk();

        /*
         * 🛑 And replacing a long value with a short one is not refused for
         * the space the long one took: the budget is computed over the
         * domain's OTHER headers plus this one.
         */
        $this->withToken($token)
            ->putJson('/api/v3/domains/'.$domain.'/header-policies/referrer-policy', [
                'value' => 'no-referrer',
            ])
            ->assertOk();

        $this->withToken($token)
            ->putJson('/api/v3/domains/'.$domain.'/header-policies/report-to', ['value' => $long])
            ->assertOk();
    }

    /** A single value over the cap, named in the refusal. */
    public function test_a_value_over_the_cap_is_refused_with_the_cap(): void
    {
        [, $token, $domain] = $this->domainOf();

        $this->withToken($token)
            ->putJson('/api/v3/domains/'.$domain.'/header-policies/content-security-policy', [
                'value' => str_repeat('a', HeaderPolicies::MAX_VALUE_BYTES + 1),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain.header_value_too_large');
    }

    /** A token without the domain capability may read and may not write. */
    public function test_a_token_without_the_domain_capability_cannot_set_one(): void
    {
        [$organisation, $token, $domain] = $this->domainOf();

        $readOnly = $this->mintFor($organisation, [Capability::OrganisationView]);

        $this->withToken($readOnly)
            ->getJson('/api/v3/domains/'.$domain.'/header-policies')
            ->assertOk();

        $this->withToken($readOnly)
            ->putJson('/api/v3/domains/'.$domain.'/header-policies/referrer-policy', [
                'value' => 'no-referrer',
            ])
            ->assertStatus(403);

        $this->assertSame(0, HttpHeaderPolicy::query()->count());

        // The capable token still works, so the 403 was the capability and not
        // the request.
        $this->withToken($token)
            ->putJson('/api/v3/domains/'.$domain.'/header-policies/referrer-policy', [
                'value' => 'no-referrer',
            ])
            ->assertOk();
    }

    /**
     * @return array{0: Organisation, 1: string, 2: string}
     */
    private function domainOf(): array
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'slug' => 'headers-'.bin2hex(random_bytes(4)),
            'name' => 'Header Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->forget();

        $token = $this->mintFor($organisation);

        $domain = $this->withToken($token)
            ->postJson('/api/v3/domains', ['host' => 'docs-'.bin2hex(random_bytes(4)).'.example'])
            ->assertCreated()
            ->json('data.id');

        return [$organisation, $token, (string) $domain];
    }

    /**
     * @param  list<Capability>|null  $capabilities
     */
    private function mintFor(Organisation $organisation, ?array $capabilities = null): string
    {
        $this->context->for($organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $organisation,
            name: 'headers-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities ?? [
                Capability::OrganisationView,
                Capability::OrganisationDomainManage,
            ],
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
