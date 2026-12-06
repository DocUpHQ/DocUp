<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Tls;

use App\Tls\Acme\AcmeClient;
use PHPUnit\Framework\TestCase;

/**
 * The `badNonce` retry budget, which is a reliability figure rather than a
 * formality (RFC 8555 §6.5).
 *
 * 🛑 This test exists because the defect it guards is invisible to every
 * other kind of test. A client with one retry passes the live issuance suite
 * roughly ninety-eight times in a hundred, so it reads as a flaky test
 * rather than as a client that will fail for one operator, once,
 * unreproducibly. It was found when CI went red on two consecutive
 * rejections during `newAccount` — which is to say, by luck.
 *
 * The two ways the fix could be undone are both covered: shrinking the
 * budget, and silencing the server that proves the budget is needed.
 */
final class AcmeNonceBudgetTest extends TestCase
{
    /**
     * Pebble's documented default: the percentage of *good* nonces it
     * rejects on purpose, to catch clients that skip the retry.
     */
    private const REJECTION_RATE = 0.05;

    /**
     * Signed POSTs in one issuance: `newAccount`, `newOrder`, one `authz`,
     * one `challenge`, the authz polls, `finalize`, the order poll and
     * `certificate`. Any of them can be rejected, so the per-issuance
     * failure probability is this multiple of the per-request one.
     */
    private const POSTS_PER_ISSUANCE = 9;

    /**
     * One failed issuance in a hundred thousand. Below operator-visible:
     * an installation renewing monthly would meet it about once every eight
     * thousand years, and the queued job retries anyway.
     */
    private const ACCEPTABLE_FAILURE_RATE = 1.0e-5;

    public function test_the_retry_budget_is_large_enough_for_a_server_that_rejects_good_nonces(): void
    {
        $budget = (new \ReflectionClass(AcmeClient::class))->getConstant('MAX_NONCE_RETRIES');

        self::assertIsInt($budget);

        // Every attempt must be rejected for the issuance to fail, and the
        // budget buys attempts, not retries - hence the + 1.
        $failureRate = self::POSTS_PER_ISSUANCE * self::REJECTION_RATE ** ($budget + 1);

        self::assertLessThan(
            self::ACCEPTABLE_FAILURE_RATE,
            $failureRate,
            sprintf(
                'A budget of %d retries fails one issuance in %.0f against a server that rejects %.0f%% of good nonces.',
                $budget,
                1 / $failureRate,
                self::REJECTION_RATE * 100,
            ),
        );
    }

    /**
     * 🛑 The prefix trap. `badNonce` and `badSignatureAlgorithm` share
     * `urn:ietf:params:acme:error:bad`, and a substring test would retry a
     * signature the server will never accept - turning one clear failure
     * into five identical ones and hiding the real cause behind the last.
     */
    public function test_only_an_exact_bad_nonce_urn_is_retried(): void
    {
        $isBadNonce = new \ReflectionMethod(AcmeClient::class, 'isBadNonce');

        self::assertTrue($isBadNonce->invoke(null, ['type' => 'urn:ietf:params:acme:error:badNonce']));

        foreach ([
            'urn:ietf:params:acme:error:badSignatureAlgorithm',
            'urn:ietf:params:acme:error:badCSR',
            'urn:ietf:params:acme:error:rateLimited',
            'urn:ietf:params:acme:error:badNonce ',
            'badNonce',
        ] as $other) {
            self::assertFalse(
                $isBadNonce->invoke(null, ['type' => $other]),
                $other.' must not be retried as a nonce rejection.',
            );
        }

        self::assertFalse($isBadNonce->invoke(null, []), 'A problem document with no type must not be retried.');
    }

    /**
     * 🛑 The repair that would undo the repair.
     *
     * `PEBBLE_WFE_NONCEREJECT=0` turns off the random rejection, and it is
     * the obvious thing to reach for when the issuance suite fails on a
     * nonce. It would make CI green and the retry path dead at the same
     * time, which is the state this whole file exists to prevent returning
     * to. If the rejection genuinely has to be configured, the budget above
     * loses its evidence and the amendment belongs in the specification.
     */
    public function test_the_reference_server_still_rejects_good_nonces(): void
    {
        $compose = (string) file_get_contents(__DIR__.'/../../../compose.tls.yaml');

        self::assertStringNotContainsString(
            'PEBBLE_WFE_NONCEREJECT',
            $compose,
            'Pebble\'s random nonce rejection is what proves the retry works; do not configure it away.',
        );
    }
}
