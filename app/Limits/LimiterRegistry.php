<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Limits;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Enums\LimiterName;
use App\Metrics\MetricStore;
use App\Metrics\Sli;
use App\Models\Organisation;
use App\Support\Uuid;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * §9.3.5's registry: a limiter's figure in force, and the one place its hits
 * are counted.
 *
 * An organisation's override wins, then the operator's environment, then
 * {@see LimiterName::default()}. 🛑 Overrides are the operator's
 * (`docup:limits`) and not an organisation administrator's: a limit protects
 * the installation every organisation shares, so the one being limited cannot
 * be the one who raises it.
 */
final readonly class LimiterRegistry
{
    public const int MIN = 1;

    public const int MAX = 100_000;

    /** @param  MetricStore  $metrics  §8.24.18's count of limiter hits */
    public function __construct(private MetricStore $metrics) {}

    /**
     * Requests a minute, for an organisation or for the installation.
     *
     * @param  string|null  $organisationId  raw 16 bytes
     */
    public function perMinute(LimiterName $limiter, ?string $organisationId = null): int
    {
        return $this->override($limiter, $organisationId) ?? self::installation($limiter);
    }

    /**
     * Every limiter's figure in force for an organisation, by name.
     *
     * @param  string|null  $organisationId  raw 16 bytes; null for the installation's
     * @return array<string, array{per_minute: int, overridden: bool}>
     */
    public function inForce(?string $organisationId): array
    {
        $figures = [];

        foreach (LimiterName::cases() as $limiter) {
            $override = $this->override($limiter, $organisationId);
            $figures[$limiter->value] = ['per_minute' => $override ?? self::installation($limiter), 'overridden' => $override !== null];
        }

        return $figures;
    }

    /**
     * A route limiter for one key.
     *
     * An organisation with an override gets its own bucket. Without one, the
     * bucket is shared by every organisation, so an address cannot multiply
     * its allowance by naming many of them.
     *
     * @param  string  $key  what is being limited; 🛑 it reaches the cache, so
     *                       never a credential
     * @param  string|null  $organisationId  raw 16 bytes
     */
    public function limit(LimiterName $limiter, string $key, ?string $organisationId = null): Limit
    {
        $override = $this->override($limiter, $organisationId);
        $bucket = $limiter->value.':'.($override === null ? '' : 'org:'.bin2hex((string) $organisationId).':').$key;

        return Limit::perMinute($override ?? self::installation($limiter))
            ->by($bucket)
            ->response(function (Request $request, array $headers) use ($limiter): never {
                $this->count($limiter);

                throw new ThrottleRequestsException('Too Many Attempts.', null, $headers);
            });
    }

    /**
     * Count one request against a limiter, where the key is known only after
     * authentication.
     *
     * @param  string  $key  as for {@see Limit()}
     * @param  string  $organisationId  raw 16 bytes
     * @return int|null seconds to wait, or null when the request may go on
     */
    public function hit(LimiterName $limiter, string $key, string $organisationId): ?int
    {
        $bucket = $limiter->value.':'.bin2hex($organisationId).':'.$key;

        // The increment answers the count, so two requests at once cannot both be the last allowed.
        if (RateLimiter::increment($bucket) <= $this->perMinute($limiter, $organisationId)) {
            return null;
        }

        $this->count($limiter);

        return max(1, RateLimiter::availableIn($bucket));
    }

    /**
     * Set or clear one organisation's override, audited.
     *
     * @param  int|null  $perMinute  null clears it
     * @param  string|null  $actorId  raw 16 bytes; null from the operator's shell
     *
     * @throws \InvalidArgumentException when the figure is out of range
     */
    public function set(Organisation $organisation, LimiterName $limiter, ?int $perMinute, ?string $actorId): void
    {
        if ($perMinute !== null && ($perMinute < self::MIN || $perMinute > self::MAX)) {
            throw new \InvalidArgumentException(sprintf('A limit is from %d to %d a minute.', self::MIN, self::MAX));
        }

        $before = $this->override($limiter, $organisation->id);

        if ($before === $perMinute) {
            return;
        }

        DB::transaction(static function () use ($organisation, $limiter, $perMinute, $actorId, $before): void {
            if ($perMinute === null) {
                DB::table('organisation_limits')->where('organisation_id', $organisation->id)->where('limiter', $limiter->value)->delete();
            } else {
                DB::table('organisation_limits')->upsert([[
                    'id' => Uuid::toBytes(Uuid::v7()),
                    'organisation_id' => $organisation->id,
                    'limiter' => $limiter->value,
                    'per_minute' => $perMinute,
                    'updated_at' => now(),
                ]], ['organisation_id', 'limiter'], ['per_minute', 'updated_at']);
            }

            Audit::record(
                action: 'organisation.limit_updated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisation->id,
                actorId: $actorId,
                subjectType: 'organisation',
                subjectId: $organisation->id,
                reasonCode: $actorId === null ? 'changed_by_operator' : 'changed_by_administrator',
                payload: ['limiter' => $limiter->value, 'before' => $before, 'after' => $perMinute],
            );
        });
    }

    /** The operator's figure for the installation, or the documented default when it cannot be read. */
    private static function installation(LimiterName $limiter): int
    {
        $configured = config('docup.limits.'.$limiter->value);

        // Uncast, as config/retention.php explains: `(int) 'sixty'` is a limit of nought.
        return is_numeric($configured) ? max(self::MIN, min(self::MAX, (int) $configured)) : $limiter->default();
    }

    private function override(LimiterName $limiter, ?string $organisationId): ?int
    {
        if ($organisationId === null) {
            return null;
        }

        $figure = DB::table('organisation_limits')->where('organisation_id', $organisationId)->where('limiter', $limiter->value)->value('per_minute');

        return is_numeric($figure) ? (int) $figure : null;
    }

    private function count(LimiterName $limiter): void
    {
        $this->metrics->increment(Sli::LimiterHits, ['limiter' => $limiter->value]);
    }
}
