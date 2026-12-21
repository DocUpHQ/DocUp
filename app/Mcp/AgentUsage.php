<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Analytics\AnalyticsRecorder;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Support\Uuid;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.24.14's rollups, and the only writer of `agent_usage_hourly`.
 *
 * Tool calls are not audit events one by one, "since their volume would drown
 * the chain". Each adds to one row for its hour, organisation, principal,
 * client, tool and project.
 *
 * The write is one atomic `INSERT … ON DUPLICATE KEY UPDATE` that adds to the
 * stored value, for {@see AnalyticsRecorder}'s reasons: Laravel's `upsert()`
 * would set it. A failure is reported and swallowed, because an agent's answer
 * is ready by the time anything is counted.
 */
final readonly class AgentUsage
{
    /** How often a write that lost a deadlock is tried. */
    private const int ATTEMPTS = 3;

    /** @param  AnalyticsRecorder  $analytics  §8.17.5's query rollup, for a search */
    public function __construct(private AnalyticsRecorder $analytics) {}

    /**
     * Count one call that reached a tool.
     *
     * @param  Request  $request  the HTTP request, for an objection header only
     * @param  string  $tool  a name DocUp offers, or a method's
     * @param  bool  $refused  whether the tool answered an error
     * @param  int  $bytes  the size of the answer
     */
    public function record(Request $request, McpCall $call, string $tool, bool $refused, int $bytes): void
    {
        try {
            $this->add($call, $tool, $refused, $bytes);
        } catch (\Throwable $failure) {
            SwallowedErrors::report(SwallowSite::AgentUsage, $failure);
        }

        $query = $refused ? null : $call->tally->query();

        if ($query === null) {
            return;
        }

        try {
            foreach ($call->tally->searches() as $searched) {
                $this->analytics->agentSearch($request, $searched['target'], $call->principal->key(), $query, $searched['results']);
            }
        } catch (\Throwable $failure) {
            SwallowedErrors::report(SwallowSite::AnalyticsAgentSearch, $failure);
        }
    }

    private function add(McpCall $call, string $tool, bool $refused, int $bytes): void
    {
        [$kind, $principalId] = $call->principal->person();
        $client = $call->principal->client;
        $projectId = $call->tally->projectId();
        $now = now();

        // Every part is fixed-width or free of the separator, so no two sets of dimensions share a hash.
        $dimensions = hash('sha256', implode("\n", [
            $kind,
            bin2hex((string) $principalId),
            $client === null ? '' : hash('sha256', $client),
            bin2hex((string) $projectId),
            $tool,
        ]), true);

        $row = [
            Uuid::v7(), $call->organisation->id, $now->copy()->startOfHour(), $kind, $principalId, $client, $projectId, $tool, $dimensions,
            1, $call->tally->results(), max(0, $bytes), $refused ? 1 : 0, $now, $now,
        ];

        DB::transaction(static fn (): bool => DB::statement(
            'INSERT INTO `agent_usage_hourly` (`id`, `organisation_id`, `hour`, `principal_kind`, `principal_id`, `client`, `project_id`, `tool`, '
            .'`dimension_hash`, `calls`, `results`, `bytes`, `refusals`, `created_at`, `updated_at`) '
            .'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) AS `new` ON DUPLICATE KEY UPDATE '
            .'`calls` = `agent_usage_hourly`.`calls` + `new`.`calls`, '
            .'`results` = `agent_usage_hourly`.`results` + `new`.`results`, '
            .'`bytes` = `agent_usage_hourly`.`bytes` + `new`.`bytes`, '
            .'`refusals` = `agent_usage_hourly`.`refusals` + `new`.`refusals`, '
            .'`updated_at` = `new`.`updated_at`',
            $row,
        ), self::ATTEMPTS);
    }
}
