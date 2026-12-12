<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Readers;

use App\Readers\HandoffRefused;
use App\Readers\HandoffRejection;
use PHPUnit\Framework\TestCase;

/**
 * A refused hand-off carries its cause twice: as the case a caller branches
 * on, and as a message for the log. The message defaults to the case, so a
 * refusal raised without a detail still says which one it was.
 */
final class HandoffRefusedTest extends TestCase
{
    public function test_a_refusal_without_a_detail_is_logged_as_its_cause(): void
    {
        $refused = HandoffRefused::of(HandoffRejection::Expired);

        $this->assertSame(HandoffRejection::Expired, $refused->rejection);
        $this->assertSame('expired', $refused->getMessage());
        $this->assertSame('handoff.expired', $refused->identifier());
    }

    public function test_a_refusal_with_a_detail_is_logged_with_it(): void
    {
        $refused = HandoffRefused::of(HandoffRejection::DomainNotServable, 'the domain is suspended');

        $this->assertSame(HandoffRejection::DomainNotServable, $refused->rejection);
        $this->assertSame('the domain is suspended', $refused->getMessage());
        $this->assertSame('handoff.domain_not_servable', $refused->identifier());
    }
}
