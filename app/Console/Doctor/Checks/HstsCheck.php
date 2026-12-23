<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Models\Domain;

/**
 * 🛑 Custom domains serving without HSTS (ASVS 5.0.0 V3.4.1).
 *
 * §8.10.19 makes HSTS default to **off** and that default is right: a
 * hostname an operator has just pointed at DocUp may also serve their own
 * application, and committing it to HTTPS-only for a year - on a product's
 * initiative, over paths the product has never seen - breaks sites DocUp
 * is not responsible for. `includeSubDomains` makes that worse, which is
 * why it is a validation error over another tenant's hostname.
 *
 * But a deliberate default is not the same as a visible one. Before Phase
 * 37 nothing in the product told an operator that a verified, serving
 * custom domain had no HSTS policy, so the honest reading of V3.4.1 was
 * "not met, and nobody would ever find out". This check is the half that
 * makes the compensating control true: the matrix row for V3.4.1 states
 * that DocUp defaults HSTS off and reports every domain where it is off,
 * and this is what does the reporting.
 *
 * A warning rather than a failure, for the same reason the database
 * transport check warns: it is reporting the shipped default, and a check
 * that goes red on the shipped default is a check operators learn to
 * scroll past - which costs more than it finds.
 */
final class HstsCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $ref = 'SPEC 8.10.19';

        try {
            $serving = Domain::query()
                ->withoutGlobalScopes()
                ->where('kind', 'custom')
                ->where('state', 'active')
                ->get(['host', 'hsts_max_age', 'shared_origin']);

            if ($serving->isEmpty()) {
                $report->pass('HSTS', 'no custom domain is serving yet', $ref);

                return;
            }

            $without = $serving->filter(static fn (Domain $d): bool => $d->hsts_max_age === null);

            if ($without->isEmpty()) {
                $report->pass(
                    'HSTS',
                    'every serving custom domain carries a policy ('.$serving->count().')',
                    $ref,
                );

                return;
            }

            /*
             * Named, up to five, rather than counted. "3 domains" sends an
             * operator to a list; the hostnames are the remedy's argument.
             */
            $named = $without->take(5)->map(static fn (Domain $d): string => $d->host)->implode(', ');
            $more = $without->count() > 5 ? ' and '.($without->count() - 5).' more' : '';

            $report->warn(
                'HSTS',
                "No HSTS policy on {$without->count()} of {$serving->count()} serving custom domains: "
                ."{$named}{$more}. A first visit over plaintext is therefore downgradeable, even though "
                .'every later one is redirected to HTTPS. 🛑 Off is the deliberate default (a hostname '
                .'may serve the operator\'s own application too, and a year of HTTPS-only is not a '
                .'product\'s decision to make), so this is a warning: set a max-age per domain where '
                .'you own the whole hostname, with `docup:domains:hsts <host> --max-age=31536000`. '
                .'includeSubDomains is refused on a shared apex.',
                $ref,
            );
        } catch (\Throwable $e) {
            $report->warn('HSTS', $e->getMessage(), $ref);
        }
    }
}
