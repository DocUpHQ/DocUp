<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\Doctor\Checks\DatabaseCheck;
use App\Console\Doctor\Checks\FeatureFlagsCheck;
use App\Console\Doctor\Doctor;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 🛑 RM-644 (§8.1.9): a doctor check that throws is a FAIL row, and the
 * checks after it still run. With the database down, one threw and doctor
 * printed a stack trace and none of its rows.
 */
final class DoctorCheckFailureTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_check_that_throws_is_a_failure_and_the_rest_still_run(): void
    {
        $this->app->bind(FeatureFlagsCheck::class, static fn (): DoctorCheck => new class implements DoctorCheck
        {
            public function run(DoctorReport $report): void
            {
                throw new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused');
            }
        });

        $report = app(Doctor::class)->run();
        $rows = $report->results();

        $failed = array_values(array_filter($rows, static fn (array $row): bool => $row['check'] === 'FeatureFlagsCheck'));
        $this->assertCount(1, $failed);
        $this->assertSame('fail', $failed[0]['status']);
        $this->assertStringContainsString('Connection refused', $failed[0]['detail']);
        $this->assertTrue($report->hasFailures());

        // Every check after it still recorded something.
        $this->assertGreaterThan(count(Doctor::CHECKS) - 1, count($rows), 'the checks after the one that threw did not run');
    }

    /** And the database's own check comes before the checks that read it. */
    public function test_the_database_is_checked_before_the_checks_that_need_it(): void
    {
        $this->assertLessThan(
            array_search(FeatureFlagsCheck::class, Doctor::CHECKS, true),
            array_search(DatabaseCheck::class, Doctor::CHECKS, true),
        );
    }
}
