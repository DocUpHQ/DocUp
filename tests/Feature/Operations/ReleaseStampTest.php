<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Operations\ReleaseLine;
use Tests\TestCase;

/**
 * 🛑 The release stamp comes from the tree, and nothing else sets it (RM-261).
 *
 * `docup:upgrade` used to read its stamp from `DOCUP_RELEASE`, which nothing in
 * the release process or the documented install ever set, so it refused every
 * installation built as the manual says. The stamp is now the `RELEASE` file a
 * tagged tree carries. These tests hold the move complete: a stamp that could
 * still come from `.env` would let a stale value outlive the release it named,
 * and the contract ledger decides what a release may remove from that number.
 */
final class ReleaseStampTest extends TestCase
{
    public function test_the_stamp_is_the_trees_release_file(): void
    {
        $this->assertSame(ReleaseLine::stampIn(base_path('RELEASE')), config('docup.release'));
    }

    /**
     * 🛑 An installation whose `.env` still names a release is stamped by its
     * tree, not by the leftover value.
     */
    public function test_the_environment_cannot_stamp_a_release(): void
    {
        putenv('DOCUP_RELEASE=9.9.9');
        $_ENV['DOCUP_RELEASE'] = $_SERVER['DOCUP_RELEASE'] = '9.9.9';

        try {
            $this->refreshApplication();

            $this->assertNotSame('9.9.9', config('docup.release'), 'the environment set the release stamp');
            $this->assertSame(ReleaseLine::stampIn(base_path('RELEASE')), config('docup.release'));
        } finally {
            putenv('DOCUP_RELEASE');
            unset($_ENV['DOCUP_RELEASE'], $_SERVER['DOCUP_RELEASE']);

            $this->refreshApplication();
        }
    }
}
