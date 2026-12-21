<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Install;

use App\Console\Doctor\Checks\DashboardUrlCheck;
use App\Console\Doctor\DoctorReport;
use App\Support\Origins;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * RM-387: the dashboard's address is stated once (§8.1.2).
 *
 * `.env.example` shipped `APP_URL=http://localhost:8000` and no page said to
 * change it, so a real installation invited people to a link on localhost, and
 * `docup:doctor` had nothing to say.
 */
final class DashboardAddressTest extends TestCase
{
    /** @return array<string, array{?string, ?string, int|string|null, string}> APP_URL, DOCUP_APP_HOST, DOCUP_HTTP_PORT, the address */
    public static function addresses(): array
    {
        return [
            'a real installation' => ['', 'docs-admin.example.com', '80', 'https://docs-admin.example.com'],
            'a real installation behind a proxy on another port' => ['', 'docs-admin.example.com', '8080', 'https://docs-admin.example.com'],
            'a trial, on the shipped port' => ['', 'docup.localhost', '8080', 'http://docup.localhost:8080'],
            'a trial on port 80' => ['', 'docup.localhost', '80', 'http://docup.localhost'],
            'a trial with no port stated' => [null, 'docup.localhost', null, 'http://docup.localhost'],
            'an address the operator set' => ['https://docs-admin.example.com:8443/', 'docs-admin.example.com', '80', 'https://docs-admin.example.com:8443'],
            'no hostname at all' => [null, null, null, 'http://localhost'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_the_address_follows_the_hostname(?string $url, ?string $host, int|string|null $port, string $expected): void
    {
        $this->assertSame($expected, Origins::dashboardUrl($url, $host, $port));
    }

    /** 🛑 The file an operator copies must not carry an address of its own. */
    public function test_the_shipped_settings_leave_it_to_the_hostname(): void
    {
        $example = (string) file_get_contents(base_path('.env.example'));

        $this->assertMatchesRegularExpression('/^APP_URL=$/m', $example);
        $this->assertStringContainsString("Origins::dashboardUrl(env('APP_URL')", (string) file_get_contents(config_path('app.php')));
    }

    public function test_doctor_fails_an_address_on_another_host(): void
    {
        config(['docup.origins.app' => 'docs-admin.example.com', 'app.url' => 'http://localhost:8000']);
        $row = $this->row();

        $this->assertSame('fail', $row['status']);
        $this->assertStringContainsString('Leave APP_URL blank', $row['detail']);
        $this->assertStringContainsString('docs-admin.example.com', $row['detail']);

        config(['app.url' => 'https://docs-admin.example.com']);
        $this->assertSame('pass', $this->row()['status']);
    }

    /** @return array{status: string, check: string, detail: string, ref: string} */
    private function row(): array
    {
        $report = new DoctorReport;
        (new DashboardUrlCheck)->run($report);
        $rows = $report->results();
        $this->assertCount(1, $rows);

        return $rows[0];
    }
}
