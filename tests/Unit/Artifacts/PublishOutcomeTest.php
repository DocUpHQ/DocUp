<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Artifacts;

use App\Artifacts\PublishOutcome;
use App\Models\ProjectVersionManifest;
use PHPUnit\Framework\TestCase;

/**
 * RM-228: the three ways a publish can leave the pointer where it was are
 * told apart, because each has a different remedy.
 */
final class PublishOutcomeTest extends TestCase
{
    public function test_a_publish_has_no_refusal(): void
    {
        $this->assertNull((new PublishOutcome(true, null, new ProjectVersionManifest, null))->refusal());
    }

    public function test_the_approval_gate_is_its_own_refusal(): void
    {
        $this->assertSame('awaiting_approval', (new PublishOutcome(false, null, null, null, awaitingApproval: true))->refusal());
    }

    public function test_a_pin_is_its_own_refusal(): void
    {
        $this->assertSame('pinned', (new PublishOutcome(false, null, null, null))->refusal());
    }

    public function test_a_lost_race_minted_a_manifest_it_did_not_install(): void
    {
        $this->assertSame('lost_race', (new PublishOutcome(false, null, new ProjectVersionManifest, null))->refusal());
    }
}
