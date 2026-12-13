<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Docs\DogfoodPlan;
use Tests\TestCase;

/**
 * 🛑 Nothing an operator reads places a gap in a phase still to come (RM-266).
 *
 * Every phase of §17's plan is built, so "LDAP is a later phase" is no longer a
 * plan. It is a false statement about the product, and the operator who reads
 * it believes it. Four pages and one generated token description said that
 * kind of thing about features that had shipped. One of them described a
 * security header, which was being sent, as protecting nothing. The
 * phase-history ratchet could not see any of them, because none names a phase
 * by number.
 *
 * A gap that is real is named as what it is: a §4.2 non-goal, a P2 item, or a
 * §18 assumption still to verify. The manual does that, and this test leaves
 * those words alone: "it is not built" is true of per-project CSS, which waits
 * on §18.22.
 *
 * The walk is every page of the manual, generated pages included, so a
 * registry's description is read where the operator reads it, and the
 * repository's README.
 */
final class LaterPhaseClaimsTest extends TestCase
{
    /** The phrasings that place a gap in a phase still to come. */
    private const string LATER = '/\b(?:later|future|subsequent) phases?\b'
        .'|\bnot yet (?:built|enforced|implemented|shipped|wired)\b'
        .'|\bnot (?:built|enforced|implemented|shipped|wired) yet\b/i';

    public function test_no_page_places_a_gap_in_a_later_phase(): void
    {
        $pages = [...DogfoodPlan::sourcePages(), 'README.md'];

        // A walk over nothing passes, so the walk is shown to have walked.
        $this->assertGreaterThan(20, count($pages), 'the manual has fewer pages than this test was written against');

        $claims = [];

        foreach ($pages as $page) {
            $lines = file(base_path($page), FILE_IGNORE_NEW_LINES);

            $this->assertIsArray($lines, "{$page} could not be read");

            foreach ($lines as $index => $line) {
                if (preg_match(self::LATER, $line) === 1) {
                    $claims[] = $page.':'.($index + 1).': '.trim($line);
                }
            }
        }

        $this->assertSame(
            [],
            $claims,
            "Operator-facing text places a gap in a phase still to come. Every phase of §17 is built, so say\n"
                ."what holds, or name the gap as a §4.2 non-goal, a P2 item or a §18 assumption:\n"
                .implode("\n", $claims),
        );
    }

    /**
     * The pattern finds the sentences that were false, and passes the ones
     * that state a real gap or a timing.
     */
    public function test_a_planted_claim_is_caught_and_a_true_gap_is_not(): void
    {
        foreach ([
            'LDAP is a later phase.',
            'Notification routing is a future phase.',
            '**Stored and validated; not yet enforced** — the header ships later.',
            'the rest belongs to parts of DocUp that are not built yet',
        ] as $claim) {
            $this->assertSame(1, preg_match(self::LATER, $claim), "not caught: {$claim}");
        }

        foreach ([
            'It is in the specification (§8.14.9) and it is not built.',
            'A freshly tightened policy is *not yet* in force for the index.',
            'SCIM is not in this release: it is P2 (§8.12.26).',
            'a certificate expired or not yet valid',
        ] as $gap) {
            $this->assertSame(0, preg_match(self::LATER, $gap), "caught, and true: {$gap}");
        }
    }
}
