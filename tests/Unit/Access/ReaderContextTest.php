<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Access\AccessLeaf;
use App\Access\ReaderContext;
use App\Auth\AccessLevel;
use PHPUnit\Framework\TestCase;

/**
 * {@see ReaderContext::withCredentialRejected()}, the copy the resolver makes
 * when it refused a grant or session handle this project issued (RM-222).
 *
 * §8.12.23 case (a) answers a refused credential with a challenge rather than
 * the 404, and EffectiveAccess reads that from these two flags. A copy that
 * dropped either one would turn every replayed cookie back into a 404, and a
 * copy that dropped anything else would change who the reader is.
 */
final class ReaderContextTest extends TestCase
{
    public function test_a_rejected_credential_is_marked_presented_and_rejected(): void
    {
        $context = ReaderContext::anonymous()->withCredentialRejected();

        $this->assertTrue($context->credentialPresented);
        $this->assertTrue($context->credentialRejected);
    }

    public function test_marking_a_rejection_keeps_everything_else(): void
    {
        $before = new ReaderContext(
            level: AccessLevel::Authenticated,
            satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Binding],
            satisfiedBindings: ['binding-a'],
            subject: 'dana',
            breakGlassId: str_repeat("\x01", 16),
        );

        $after = $before->withCredentialRejected();

        $this->assertSame($before->level, $after->level);
        $this->assertSame($before->satisfiedLeaves, $after->satisfiedLeaves);
        $this->assertSame($before->satisfiedBindings, $after->satisfiedBindings);
        $this->assertSame($before->scope, $after->scope);
        $this->assertSame($before->subject, $after->subject);
        $this->assertSame($before->scopes, $after->scopes);
        $this->assertSame($before->breakGlassId, $after->breakGlassId);
        $this->assertFalse($before->credentialRejected, 'the original is not changed');
    }
}
