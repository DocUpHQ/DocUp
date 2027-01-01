<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Domains;

use App\Domains\DomainRefused;
use App\Domains\DomainRejection;
use App\Domains\HeaderAllowlist;
use App\Serving\ArtifactHandoff;
use App\Serving\DomainHeaders;
use Tests\TestCase;

/**
 * 🛑 §8.10.22's byte-identical assertion.
 *
 * > "Per-domain custom response headers MUST be restricted to a single
 * > shared allowlist constant, asserted **byte-identical** between the
 * > application and the proxy configuration by an automated test."
 *
 * The requirement names the test because both failure modes are silent. A
 * header the application accepts and the proxy strips looks to an operator
 * like their configuration did not save; a header the proxy passes and the
 * application never validated is an injection point on every response from
 * that hostname. Neither raises an error anywhere, so nothing but a
 * character-for-character comparison catches a list edited in one place.
 */
final class HeaderAllowlistTest extends TestCase
{
    /**
     * 🛑 The two lists are the same list, in the same order, in every place
     * the proxy emits them (RM-816).
     *
     * nginx replaces the header set on a handoff, so it emits an allowlisted
     * header only if it is named in the handoff location. Both handoff
     * locations (`/_internal/` and `/_encoded/`) carry the list, and each must
     * equal the constant: a header the application accepts and nginx drops
     * is a header an operator set and no reader received.
     */
    public function test_the_application_and_the_proxy_agree_byte_for_byte(): void
    {
        $lists = HeaderAllowlist::fromFile(base_path(HeaderAllowlist::FILE));

        $this->assertCount(2, $lists, 'each of the two nginx handoff locations carries the list once');

        foreach ($lists as $list) {
            $this->assertSame(HeaderAllowlist::NAMES, $list, HeaderAllowlist::FILE.' and HeaderAllowlist::NAMES have diverged');
        }

        // The one name the blocks leave to the serving path's own list is on it.
        $this->assertContains('Content-Security-Policy', ArtifactHandoff::NGINX_REEMITTED_HEADERS);
    }

    /**
     * 🛑 Order is part of it.
     *
     * A set comparison would pass on two lists that agree on membership and
     * differ in order — which reads as noise in a diff and makes the next
     * divergence harder to see, not easier. Asserted separately so a future
     * reader does not "simplify" the comparison above into `sort()`.
     */
    public function test_the_allowlist_is_sorted(): void
    {
        $sorted = HeaderAllowlist::NAMES;
        sort($sorted, SORT_STRING);

        $this->assertSame($sorted, HeaderAllowlist::NAMES, 'keep the allowlist alphabetical');
    }

    /**
     * 🛑 Nothing an operator may set overrides a serving-path **decision**.
     *
     * `Cache-Control` and `Vary` are §9.3.2's privacy answer, `X-Robots-Tag`
     * is derived from §8.10.2's canonical mode, `Link` carries
     * `rel=canonical`. Overriding one of those is overriding a decision, and
     * the worst case makes a private project's pages publicly cacheable from
     * one hostname's configuration.
     */
    public function test_no_allowlisted_header_overrides_a_serving_decision(): void
    {
        $this->assertSame(
            [],
            HeaderAllowlist::assertDisjointFromHandoff(),
            'a per-domain header may not override a header the serving path decides',
        );
    }

    /**
     * 🛑 And every protected name is one the serving path actually sets.
     *
     * A protected list that drifted into names nobody emits would protect
     * nothing while looking like it did.
     */
    public function test_every_protected_header_is_one_the_serving_path_emits(): void
    {
        $this->assertSame(
            [],
            HeaderAllowlist::unmatchedServingDecisions(),
            'SERVING_DECISIONS names a header §8.9.8 does not preserve',
        );
    }

    /**
     * 🛑 `Content-Security-Policy` is allowlisted although the serving path
     * sets one, and that is deliberate: an operator's policy is ADDED to
     * DocUp's, as a second policy a browser also enforces, so it can only
     * narrow (RM-816; {@see DomainHeaders}). Asserted because it
     * is the one overlap with the serving path.
     */
    public function test_content_security_policy_is_deliberately_combinable(): void
    {
        $this->assertTrue(HeaderAllowlist::permits('content-security-policy'));
        $this->assertContains('Content-Security-Policy', ArtifactHandoff::PRESERVED_HEADERS);
    }

    /** Case-insensitive, because HTTP field names are. */
    public function test_the_check_ignores_case(): void
    {
        $this->assertTrue(HeaderAllowlist::permits('X-Frame-Options'));
        $this->assertTrue(HeaderAllowlist::permits('  referrer-policy  '));
        $this->assertFalse(HeaderAllowlist::permits('Set-Cookie'));
    }

    /** 🛑 And the refusal is a refusal, not a filter. */
    public function test_a_header_outside_the_allowlist_is_refused(): void
    {
        try {
            HeaderAllowlist::assertUsable(['Referrer-Policy' => 'no-referrer', 'Set-Cookie' => 'a=b']);
            $this->fail('Set-Cookie was accepted as a per-domain header');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::HeaderNotAllowed, $refused->rejection);
            $this->assertStringContainsString('Set-Cookie', $refused->getMessage());
        }
    }
}
