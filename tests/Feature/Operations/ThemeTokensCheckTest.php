<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Branding\CascadeLevel;
use App\Branding\ThemeRevisions;
use App\Console\Doctor\Checks\ThemeTokensCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 §8.14.1, §10.7: doctor reads the token table it was promised.
 *
 * Nothing ran `docup:branding-sync` and nothing read `token_definitions`, so
 * the table was empty everywhere and a theme naming a removed token went
 * unreported (RM-801, B25-17).
 */
final class ThemeTokensCheckTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_stale_table_and_a_removed_token_are_reported(): void
    {
        DB::table('token_definitions')->delete();
        $this->assertSame('warn', $this->verdict(), 'an empty table was reported as current');

        $this->assertSame(0, Artisan::call('docup:branding-sync'));
        $this->assertSame('pass', $this->verdict());

        $revisions = ThemeRevisions::make(null, null);
        $published = $revisions->publish($revisions->draft(
            level: CascadeLevel::Installation,
            scopeId: null,
            organisationId: null,
            tokens: ['color.brand.primary' => '#0b5cd5'],
        ));

        $tokens = json_decode((string) DB::table('theme_revisions')->where('id', $published->id)->value('tokens'), true);
        $this->assertIsArray($tokens);
        $tokens['x-retired.callout.surface'] = '#ffffff';
        DB::table('theme_revisions')->where('id', $published->id)->update(['tokens' => json_encode($tokens)]);

        $report = new DoctorReport;
        (new ThemeTokensCheck)->run($report);
        $this->assertSame('warn', $report->results()[0]['status'] ?? null);
        $this->assertStringContainsString('x-retired.callout.surface', $report->results()[0]['detail']);
    }

    private function verdict(): ?string
    {
        $report = new DoctorReport;
        (new ThemeTokensCheck)->run($report);

        return $report->results()[0]['status'] ?? null;
    }
}
