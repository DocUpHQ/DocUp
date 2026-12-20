<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Artifacts\OpenApiRenderers;
use App\Console\Doctor\Checks\OpenApiRenderersCheck;
use App\Console\Doctor\Doctor;
use App\Console\Doctor\DoctorReport;
use Tests\TestCase;

/**
 * §8.23.12: "`docup:doctor` reports each renderer's pinned version." And a
 * renderer the release does not carry is a warning that says what readers
 * get instead, never a failure.
 */
final class OpenApiRenderersCheckTest extends TestCase
{
    public function test_the_doctor_reports_every_renderer_or_names_the_missing_ones(): void
    {
        $this->assertContains(OpenApiRenderersCheck::class, Doctor::CHECKS);

        $report = new DoctorReport;
        (new OpenApiRenderersCheck)->run($report);
        $result = $report->results()[0];

        $installed = OpenApiRenderers::installed();

        if (count($installed) === 2) {
            $this->assertSame('pass', $result['status']);

            foreach ($installed as $name => $entry) {
                $this->assertStringContainsString($name.' '.$entry['version'], $result['detail']);
            }

            return;
        }

        $this->assertSame('warn', $result['status']);
        $this->assertStringContainsString('missing:', $result['detail']);
        $this->assertStringContainsString('download link', $result['detail']);
        $this->assertSame('SPEC 8.23.12', $result['ref']);
    }
}
