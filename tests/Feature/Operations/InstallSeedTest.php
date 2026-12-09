<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `db:seed` works, and keeps working (SPEC 15.2, SPEC 8.1.8).
 *
 * Phase 36 asks a clean host to reach a served project by following the README,
 * and the CI restore drill needs an installation with rows in it before it can
 * prove anything about a restore. Both run the seeder - and the drill was the
 * first thing in the project ever to do so, which is how it found that the
 * seeder had been broken since Phase 00: `WithoutModelEvents` suppressed the
 * `creating` event that mints every UUIDv7 primary key, so the very first
 * insert died on "Field 'id' doesn't have a default value".
 *
 * A defect that survives thirty-six phases is a missing test, not bad luck.
 */
final class InstallSeedTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * The seeder plants an account, and the account has a real UUIDv7 key.
     *
     * Asserting on the key length is the point: a seeder that inserted a row
     * with an empty or text key would satisfy a bare "a user exists" check
     * while leaving the row unjoinable against every BINARY(16) foreign key in
     * the schema (ADR 0006).
     */
    public function test_the_seeder_plants_an_account_with_a_binary_key(): void
    {
        $before = User::query()->count();

        Artisan::call('db:seed', ['--force' => true]);

        $this->assertSame($before + 1, User::query()->count());

        $key = DB::table('users')
            ->where('email', 'test@example.com')
            ->value('id');

        $this->assertIsString($key);
        $this->assertSame(16, strlen($key), 'the primary key is not 16 raw bytes');
        $this->assertSame(7, (ord($key[6]) >> 4), 'the primary key is not a UUIDv7');
    }

    /**
     * 🛑 No seeder suppresses model events.
     *
     * The generalisation of the defect above. `WithoutModelEvents` is a trait
     * most Laravel codebases can use freely; in this one it silently disables
     * primary-key generation, so the whole class of mistake is banned rather
     * than the one instance of it being fixed.
     *
     * Tokenised rather than grepped, because DatabaseSeeder's docblock names
     * the trait in order to warn the next person off it - and a check that
     * cannot tell a warning from a use is a check that punishes the comment.
     */
    public function test_no_seeder_suppresses_model_events(): void
    {
        $files = glob(database_path('seeders/*.php'));
        $this->assertIsArray($files);
        $this->assertNotEmpty($files, 'no seeders were found to check');

        foreach ($files as $file) {
            $source = file_get_contents($file);
            $this->assertIsString($source);

            $code = '';

            foreach (token_get_all($source) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $code .= is_array($token) ? $token[1] : $token;
            }

            $this->assertStringNotContainsString(
                'WithoutModelEvents',
                $code,
                basename($file).' suppresses model events, which in this codebase '
                .'suppresses UUIDv7 primary-key generation (App\Concerns\HasUuidKey)'
            );
        }
    }

    /**
     * 🛑 SPEC 8.1.8: the known-password account never reaches production.
     *
     * The guard that makes the seeder safe to put in a runbook at all. It is
     * asserted here beside the test that proves the seeder works, because the
     * two requirements pull against each other and a future fix to one is
     * exactly where the other gets dropped.
     */
    public function test_the_seeder_refuses_outside_local_and_testing(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('docup:install');

        (new DatabaseSeeder)->run();
    }
}
