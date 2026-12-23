<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\Doctor\Checks\ArtifactLinksCheck;
use App\Console\Doctor\Doctor;
use App\Console\Doctor\DoctorReport;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 🛑 §8.9.8: the doctor fails on a symbolic link in the artifact tree, which
 * the default edge, Caddy, would follow (RM-778, B43-7).
 */
final class ArtifactLinksCheckTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/docup-artifact-links-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/project/en/latest', 0o755, true);
        file_put_contents($this->root.'/project/en/latest/index.html', '<h1>built</h1>');
        config(['artifacts.root' => $this->root]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_a_tree_with_no_link_passes(): void
    {
        $this->assertContains(ArtifactLinksCheck::class, Doctor::CHECKS);
        $this->assertSame('pass', $this->checked()['status']);
    }

    public function test_a_planted_link_fails_and_is_named(): void
    {
        symlink('/etc/hostname', $this->root.'/project/en/latest/leak.html');

        $result = $this->checked();

        $this->assertSame('fail', $result['status']);
        $this->assertStringContainsString('project/en/latest/leak.html', $result['detail']);
    }

    /** @return array{status: string, check: string, detail: string, ref: string} */
    private function checked(): array
    {
        $report = new DoctorReport;
        (new ArtifactLinksCheck)->run($report);

        return $report->results()[0];
    }
}
