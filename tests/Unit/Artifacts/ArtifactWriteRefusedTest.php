<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Artifacts;

use App\Artifacts\Exceptions\ArtifactWriteRefused;
use PHPUnit\Framework\TestCase;

/**
 * §8.8.1's write-once refusal, as an operator reads it.
 *
 * The message is the whole of what an operator gets when a build is ingested
 * twice, so it is asserted whole: the key, the rule, and what to do instead.
 */
final class ArtifactWriteRefusedTest extends TestCase
{
    public function test_an_existing_key_is_refused_with_the_key_the_rule_and_the_remedy(): void
    {
        $refused = ArtifactWriteRefused::keyExists('builds/0193/html/index.html');

        $this->assertSame('artifact.key_exists', $refused->identifier());
        $this->assertSame(
            'Refusing to overwrite the existing artifact key [builds/0193/html/index.html] (§8.8.1: artifacts are '
            ."write-once).\n\nKeys derive from a build id, so this means the same build ingested "
            .'twice. Mint a new build rather than re-ingesting: the previously published bytes '
            .'are what rollback returns to (§8.8.5).',
            $refused->getMessage(),
        );
    }
}
