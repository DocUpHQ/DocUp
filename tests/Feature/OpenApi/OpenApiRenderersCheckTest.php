<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Artifacts\OpenApiRenderers;
use App\Console\Doctor\Checks\OpenApiRenderersCheck;
use App\Console\Doctor\Doctor;
use App\Console\Doctor\DoctorReport;
use App\Projects\ApiReferenceSettings;
use Tests\TestCase;

/**
 * §8.23.12: "`docup:doctor` reports each renderer's pinned version." And a
 * renderer the release does not carry is a warning that says what readers
 * get instead, never a failure.
 */
final class OpenApiRenderersCheckTest extends TestCase
{
    /**
     * Both branches, from a renderer directory of the test's own: the old
     * test took whichever one the machine's build happened to give, so the
     * other was never run (RM-770, B59-10).
     */
    public function test_the_doctor_reports_every_renderer_or_names_the_missing_ones(): void
    {
        $this->assertContains(OpenApiRenderersCheck::class, Doctor::CHECKS);

        $directory = sys_get_temp_dir().'/docup-renderers-'.bin2hex(random_bytes(4));
        mkdir($directory);
        config(['artifacts.openapi.renderers_directory' => $directory]);

        try {
            // Nothing installed: a warning that names what is missing.
            $missing = $this->checked();
            $this->assertSame('warn', $missing['status']);
            $this->assertStringContainsString('missing:', $missing['detail']);
            $this->assertStringContainsString('download link', $missing['detail']);
            $this->assertSame('SPEC 8.23.12', $missing['ref']);

            // Every renderer installed: a pass that names each with its version.
            $manifest = [];

            foreach (ApiReferenceSettings::RENDERERS as $i => $name) {
                $manifest[$name] = ['version' => '9.'.$i.'.0', 'script' => $name.'.js', 'style' => null];
            }

            file_put_contents($directory.'/'.OpenApiRenderers::MANIFEST, (string) json_encode($manifest));

            $installed = $this->checked();
            $this->assertSame('pass', $installed['status'], $installed['detail']);

            foreach ($manifest as $name => $entry) {
                $this->assertStringContainsString($name.' '.$entry['version'], $installed['detail']);
            }
        } finally {
            @unlink($directory.'/'.OpenApiRenderers::MANIFEST);
            @rmdir($directory);
        }
    }

    /** @return array{status: string, check: string, detail: string, ref: string} */
    private function checked(): array
    {
        $report = new DoctorReport;
        (new OpenApiRenderersCheck)->run($report);

        return $report->results()[0];
    }
}
