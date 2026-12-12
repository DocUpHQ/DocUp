<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Support\Facades\Redis;

/**
 * 🛑 Whether the cache store will keep a Prometheus counter.
 *
 * §15.1's counters live in the cache store between scrapes, and they carry
 * no TTL because a Prometheus counter must not fall. An eviction policy that
 * discards keys under memory pressure therefore deletes metric history
 * silently: `rate()` reads the drop as a counter reset, handles it without
 * complaint, and reports a rate of zero for a busy minute. The graph has a
 * hole and nothing anywhere has errored.
 *
 * `noeviction` refuses writes instead, which is loud. `volatile-*` only
 * evicts keys that have a TTL, and these have none. `allkeys-*` is the one
 * that bites, and it is a common choice for an installation that thinks of
 * Valkey as a cache — which it also is, for everything else in the product.
 *
 * Reported as a warning rather than a failure: the metrics are degraded, the
 * product is not. And skipped entirely when the cache is not Redis-shaped,
 * because the database and file stores do not evict and the question does
 * not arise.
 */
final class MetricsStoreCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        if (! in_array(config('cache.default'), ['redis', 'failover'], true)) {
            $report->pass(
                'Metrics store',
                'cache store `'.(string) config('cache.default').'` does not evict, so counters are safe',
                'SPEC 15.1',
            );

            return;
        }

        try {
            /** @var array<int|string, string> $policy */
            $policy = (array) Redis::connection(
                (string) config('cache.stores.redis.connection', 'cache'),
            )->command('config', ['get', 'maxmemory-policy']);

            $value = $policy['maxmemory-policy'] ?? ($policy[1] ?? null);
        } catch (\Throwable $e) {
            $report->warn(
                'Metrics store',
                'could not read the cache eviction policy: '.$e->getMessage(),
                'SPEC 15.1',
            );

            return;
        }

        if (! is_string($value)) {
            $report->warn('Metrics store', 'the cache server did not report an eviction policy', 'SPEC 15.1');

            return;
        }

        if (str_starts_with($value, 'allkeys')) {
            $report->warn(
                'Metrics store',
                'cache eviction policy is `'.$value.'`, which can discard metric counters under memory '
                .'pressure and leave holes in every graph; `noeviction` or a `volatile-*` policy keeps them',
                'SPEC 15.1',
            );

            return;
        }

        $report->pass('Metrics store', 'eviction policy `'.$value.'` keeps untimed counters', 'SPEC 15.1');
    }
}
