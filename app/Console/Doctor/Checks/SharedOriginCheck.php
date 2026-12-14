<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Auth\OrganisationContext;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Domains\SharedOrigin;
use App\Models\Domain;

/**
 * §8.10.20: every shared-origin hostname serves one privacy level and carries
 * its acknowledgement.
 *
 * 🛑 The privacy level first, and as a failure (RM-229). A shared hostname
 * that serves a public project beside a restricted one lets the public
 * project's script read the restricted one's pages in a signed-in reader's
 * browser (§14). The writes that could cause it are refused since RM-229, but
 * rows stored before then, and a version created by discovery, can be in that
 * state, and nothing else would say so.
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

            $mixed = $this->mixed($shared->map(static fn (Domain $d): string => $d->host)->values()->all());

            if ($mixed !== []) {
                $report->fail(
                    'Shared origins',
                    count($mixed).' shared-origin hostnames serve more than one privacy level: '
                    .implode('; ', array_slice($mixed, 0, 5)).(count($mixed) > 5 ? ' and '.(count($mixed) - 5).' more' : '')
                    .'. Every project on one of them shares one browser origin. Make their visibility and reader '
                    .'policies agree, or move one project to a hostname of its own.',
                    $ref,
                );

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

    /**
     * Each mixed hostname's reason, asked across every organisation: this is
     * an installation-wide check with no tenant of its own, and §8.2.1's scope
     * would otherwise refuse the mount reads.
     *
     * @param  array<int, string>  $hosts
     * @return list<string>
     */
    private function mixed(array $hosts): array
    {
        /** @var list<string> */
        return app(OrganisationContext::class)->acrossAllOrganisations(static function () use ($hosts): array {
            $mixed = [];

            foreach (Domain::query()->whereIn('host', $hosts)->orderBy('host')->get() as $domain) {
                $reason = SharedOrigin::mismatch($domain);

                if ($reason !== null) {
                    $mixed[] = $reason;
                }
            }

            return $mixed;
        });
    }
}
