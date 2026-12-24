<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Branding\TokenRegistry;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Models\TokenDefinition;
use Illuminate\Support\Facades\DB;

/**
 * §8.14.1, §10.7: the token table matches the registry, and no published
 * theme names a token the registry no longer defines.
 *
 * Both were promised and neither was checked: nothing ran
 * `docup:branding-sync`, so the table was empty everywhere, and a theme
 * naming a token a later release or an uninstalled plugin removed went
 * unreported (RM-801, B25-17). Warnings, not failures: a stale table or a
 * dropped token changes how a theme looks, not who may read what.
 */
final class ThemeTokensCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $recorded = TokenDefinition::query()->pluck('name')->all();
        $defined = array_keys(TokenRegistry::all());
        sort($recorded);
        sort($defined);

        if ($recorded !== $defined) {
            $report->warn(
                'Theme tokens',
                '`token_definitions` does not match the registry; run `docup:branding-sync`',
                'SPEC 10.7',
            );

            return;
        }

        $unknown = [];

        foreach (DB::table('theme_revisions')->where('state', 'published')->pluck('tokens') as $tokens) {
            $decoded = is_string($tokens) ? json_decode($tokens, true) : null;

            foreach (is_array($decoded) ? array_keys($decoded) : [] as $name) {
                if (! TokenRegistry::has((string) $name)) {
                    $unknown[(string) $name] = true;
                }
            }
        }

        if ($unknown !== []) {
            $names = array_keys($unknown);
            sort($names);

            $report->warn(
                'Theme tokens',
                'a published theme names tokens this installation no longer defines, which are ignored: '.implode(', ', $names),
                'SPEC 8.14.1',
            );

            return;
        }

        $report->pass('Theme tokens', count($defined).' tokens recorded; every published theme names only those', 'SPEC 10.7');
    }
}
