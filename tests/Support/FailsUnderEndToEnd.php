<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

/**
 * 🛑 One route for every end-to-end skip: a skip under `DOCUP_E2E=1` is a
 * failure (Phase 45, RM-87 Q-04).
 *
 * The TLS tests' own comments said the flag "turns a skip into a failure",
 * and none of them read it: each called `markTestSkipped` unconditionally,
 * so the §8.10 protocol floor, ACME issuance and the edge handshake could
 * report green in CI having run nothing — the state `gate.yml` moved the
 * protocol-floor probe into PHP to escape. A local run without the service
 * still skips, because there the absence is the environment's, not the
 * code's; in the job that sets the flag the service is the point.
 *
 * {@see RequiresBuildImages::skipOrFailForImages()} is the same rule for
 * build images, written before this trait.
 */
trait FailsUnderEndToEnd
{
    /** Skip outside the end-to-end job; fail inside it. */
    protected function skipOrFailEndToEnd(string $reason): never
    {
        if (getenv('DOCUP_E2E') === '1') {
            $this->fail($reason.' (DOCUP_E2E=1: a missing service is a failure, not a skip)');
        }

        $this->markTestSkipped($reason);
    }
}
