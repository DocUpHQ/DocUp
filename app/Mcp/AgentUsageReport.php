<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Auth\Providers\ReaderCredentials;
use App\Enums\LimiterName;
use App\Limits\LimiterRegistry;
use App\Models\Organisation;
use App\OAuth\ClientIdentifier;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * An organisation's agent usage (§8.24.14), for its Usage page and API v3.
 *
 * Reads `agent_usage_hourly` alone, so it can say who read how much and never
 * what: the table holds no query and no page.
 */
final readonly class AgentUsageReport
{
    /** The windows offered, in days. */
    public const array WINDOWS = [7, 28, 90];

    /** The most rows in one breakdown. */
    public const int MAX_ROWS = 100;

    private const string SUMS = 'SUM(`calls`) AS `calls`, SUM(`results`) AS `results`, SUM(`bytes`) AS `bytes`, SUM(`refusals`) AS `refusals`';

    /**
     * @param  Retention  $retention  how far back there is anything to show
     * @param  LimiterRegistry  $limits  the limits in force (§8.24.15)
     * @param  ReaderCredentials  $credentials  what an access token is called
     */
    public function __construct(private Retention $retention, private LimiterRegistry $limits, private ReaderCredentials $credentials) {}

    /**
     * The report for the last so many days, today included, in UTC.
     *
     * @param  int  $days  one of {@see WINDOWS}; anything else is the first
     * @return array{
     *     window: array{days: int, from: string, to: string, options: list<int>, retention_days: int},
     *     totals: array{calls: int, results: int, bytes: int, refusals: int},
     *     days: list<array{day: string, calls: int, results: int, bytes: int, refusals: int}>,
     *     clients: list<array{client: string|null, host: string|null, via: string, calls: int, results: int, bytes: int, refusals: int}>,
     *     readers: list<array{reader: string|null, kind: string, calls: int, results: int, bytes: int, refusals: int}>,
     *     projects: list<array{slug: string|null, name: string|null, calls: int, results: int, bytes: int, refusals: int}>,
     *     tools: list<array{tool: string, calls: int, results: int, bytes: int, refusals: int}>,
     *     limits: array{per_principal: int, per_client: int, anonymous: int}
     * }
     */
    public function forOrganisation(Organisation $organisation, int $days): array
    {
        $days = in_array($days, self::WINDOWS, true) ? $days : self::WINDOWS[0];
        $to = CarbonImmutable::now('UTC')->startOfDay();
        $from = $to->subDays($days - 1);
        $rows = static fn (): Builder => DB::table('agent_usage_hourly')
            ->where('agent_usage_hourly.organisation_id', $organisation->id)
            ->where('agent_usage_hourly.hour', '>=', $from);

        return [
            'window' => [
                'days' => $days,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'options' => self::WINDOWS,
                'retention_days' => $this->retention->days(RetentionClass::AgentUsageHourly),
            ],
            'totals' => self::counts($rows()->selectRaw(self::SUMS)->first()),
            'days' => self::each(
                $rows()->selectRaw('DATE(`hour`) AS `day`, '.self::SUMS)->groupBy('day')->orderBy('day'),
                static fn (\stdClass $row): array => ['day' => (string) $row->day] + self::counts($row),
            ),
            'clients' => self::each(
                $rows()
                    ->leftJoin('oauth_clients', 'oauth_clients.client_hash', '=', 'agent_usage_hourly.client_hash')
                    ->selectRaw('`agent_usage_hourly`.`client` AS `client`, MAX(`oauth_clients`.`name`) AS `name`, '
                        .'CASE WHEN `agent_usage_hourly`.`client` IS NULL THEN `principal_kind` ELSE \'application\' END AS `via`, '.self::SUMS)
                    ->groupBy('agent_usage_hourly.client', 'via')->orderByDesc('calls'),
                static fn (\stdClass $row): array => [
                    'client' => is_string($row->name) ? $row->name : (is_string($row->client) ? $row->client : null),
                    'host' => is_string($row->client) ? ClientIdentifier::host($row->client) : null,
                    'via' => (string) $row->via,
                ] + self::counts($row),
            ),
            'readers' => $this->readers($rows()),
            'projects' => self::each(
                $rows()
                    ->leftJoin('projects', 'projects.id', '=', 'agent_usage_hourly.project_id')
                    ->selectRaw('MAX(`projects`.`slug`) AS `slug`, MAX(`projects`.`name`) AS `name`, '.self::SUMS)
                    ->groupBy('agent_usage_hourly.project_id')->orderByDesc('calls'),
                static fn (\stdClass $row): array => [
                    'slug' => is_string($row->slug) ? $row->slug : null,
                    'name' => is_string($row->name) ? $row->name : null,
                ] + self::counts($row),
            ),
            'tools' => self::each(
                $rows()->selectRaw('`tool`, '.self::SUMS)->groupBy('tool')->orderByDesc('calls'),
                static fn (\stdClass $row): array => ['tool' => (string) $row->tool] + self::counts($row),
            ),
            'limits' => [
                'per_principal' => $this->limits->perMinute(LimiterName::McpPrincipal, $organisation->id),
                'per_client' => $this->limits->perMinute(LimiterName::McpClient, $organisation->id),
                'anonymous' => $this->limits->perMinute(LimiterName::McpAnonymous, $organisation->id),
            ],
        ];
    }

    /**
     * Who agents acted as, by the name the organisation knows them by.
     *
     * @return list<array{reader: string|null, kind: string, calls: int, results: int, bytes: int, refusals: int}>
     */
    private function readers(Builder $rows): array
    {
        $readers = $rows
            ->leftJoin('users', 'users.id', '=', 'agent_usage_hourly.principal_id')
            ->leftJoin('reader_identities', 'reader_identities.id', '=', 'agent_usage_hourly.principal_id')
            ->selectRaw('`principal_kind` AS `kind`, `principal_id`, MAX(COALESCE(`users`.`name`, `reader_identities`.`display_label`)) AS `reader`, '.self::SUMS)
            ->groupBy('principal_kind', 'principal_id')->orderByDesc('calls')->limit(self::MAX_ROWS)->get();

        $tokens = $this->credentials->labelsOf(array_values(array_filter($readers->where('kind', 'reader_token')->pluck('principal_id')->all(), is_string(...))));

        return array_values($readers->map(static function (\stdClass $row) use ($tokens): array {
            $name = is_string($row->reader) ? $row->reader : ($tokens[(string) $row->principal_id] ?? '');

            return ['reader' => $name === '' ? null : $name, 'kind' => (string) $row->kind] + self::counts($row);
        })->all());
    }

    /**
     * @template T of array<string, mixed>
     *
     * @param  \Closure(\stdClass): T  $row
     * @return list<T>
     */
    private static function each(Builder $query, \Closure $row): array
    {
        return array_values($query->limit(self::MAX_ROWS)->get()->map($row)->all());
    }

    /** @return array{calls: int, results: int, bytes: int, refusals: int} */
    private static function counts(?\stdClass $row): array
    {
        return [
            'calls' => (int) ($row->calls ?? 0),
            'results' => (int) ($row->results ?? 0),
            'bytes' => (int) ($row->bytes ?? 0),
            'refusals' => (int) ($row->refusals ?? 0),
        ];
    }
}
