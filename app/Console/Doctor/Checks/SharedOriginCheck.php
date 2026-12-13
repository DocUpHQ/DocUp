<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Models\Domain;

/**
 * §8.10.20: every shared-origin hostname carries its acknowledgement.
 *
 * The acknowledgement is written when a mount makes a hostname shared
 * (`SharedOrigin::record()`). A shared hostname without one was shared before
 * that was true (RM-226), or by a write that bypassed the mount paths, and
 * either way nobody has it on record that several projects share one browser
 * origin there. A warning, naming the hostnames, because the remedy is per
 * hostname and the state is not a fault in the installation.
 */
final class SharedOriginCheck implements DoctorCheck
{
    /** {@inheritDoc} */
    public function run(DoctorReport $report): void
    {
        $ref = 'SPEC 8.10.20';

        try {
            $shared = Domain::query()
                ->withoutGlobalScopes()
                ->where('shared_origin', true)
                ->get(['host', 'shared_origin_acknowledged_at']);

            if ($shared->isEmpty()) {
                $report->pass('Shared origins', 'no hostname is shared by more than one mount', $ref);

                return;
            }

            $unacknowledged = $shared->filter(static fn (Domain $d): bool => $d->shared_origin_acknowledged_at === null);

            if ($unacknowledged->isEmpty()) {
                $report->pass(
                    'Shared origins',
                    'every shared-origin hostname carries its acknowledgement ('.$shared->count().')',
                    $ref,
                );

                return;
            }

            $named = $unacknowledged->take(5)->map(static fn (Domain $d): string => $d->host)->implode(', ');
            $more = $unacknowledged->count() > 5 ? ' and '.($unacknowledged->count() - 5).' more' : '';

            $report->warn(
                'Shared origins',
                "{$unacknowledged->count()} shared-origin hostnames carry no acknowledgement: {$named}{$more}. "
                .'Every project mounted on one of them shares one browser origin. Remount, or detach to one '
                .'mount, to record it.',
                $ref,
            );
        } catch (\Throwable $e) {
            $report->warn('Shared origins', $e->getMessage(), $ref);
        }
    }
}
