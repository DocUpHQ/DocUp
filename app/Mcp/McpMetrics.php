<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Metrics\Exposition;
use App\Metrics\MetricStore;
use App\Metrics\Sli;

/**
 * §8.24.18's counters and histogram for the MCP server.
 *
 * Every label value is one of these lists, and {@see Exposition}
 * reads the same lists to publish them. A value written and not listed would
 * be counted and never seen, so {@see request()} folds an unlisted one.
 */
final readonly class McpMetrics
{
    /** The methods whose name is a label value; anything else is counted as `other`. */
    public const array METHODS = [
        'server/discover', 'initialize', 'ping', 'tools/list', 'tools/call',
        'resources/list', 'resources/templates/list', 'resources/read',
    ];

    /** What a message that names no method DocUp knows is counted as. */
    private const array UNREAD = ['other', 'parse', 'batch', 'invalid'];

    /** How a request that never reached its message ended. */
    private const array REFUSALS = ['transport', 'not_found', 'unauthorised', 'rate_limited'];

    private const array ANSWERS = ['ok', 'error', 'notification'];

    private const string NONE = 'none';

    /** @param  MetricStore  $store  where counts are kept between scrapes */
    public function __construct(private MetricStore $store) {}

    /** Count a request refused before its message was read. */
    public function refused(string $outcome): void
    {
        $this->store->increment(Sli::McpRequests, ['method' => self::NONE, 'tool' => self::NONE, 'outcome' => $outcome]);
    }

    /** Count a request whose message was read. */
    public function request(string $method, ?string $tool, string $outcome): void
    {
        $this->store->increment(Sli::McpRequests, [
            'method' => in_array($method, [...self::METHODS, ...self::UNREAD], true) ? $method : 'other',
            'tool' => self::tool($tool),
            'outcome' => $outcome,
        ]);
    }

    /** Record how long a request took to answer, by the tool it called. */
    public function duration(float $seconds, ?string $tool): void
    {
        $this->store->observe(Sli::McpDuration, $seconds, ['tool' => self::tool($tool)]);
    }

    /** @return list<array<string, string>> every label set {@see Sli::McpRequests} can carry */
    public static function requestLabels(): array
    {
        $sets = [];

        foreach (self::REFUSALS as $outcome) {
            $sets[] = ['method' => self::NONE, 'tool' => self::NONE, 'outcome' => $outcome];
        }

        foreach ([...self::METHODS, ...self::UNREAD] as $method) {
            foreach (self::ANSWERS as $outcome) {
                $sets[] = ['method' => $method, 'tool' => self::NONE, 'outcome' => $outcome];
            }
        }

        foreach (ToolDefinitions::NAMES as $tool) {
            foreach (['ok', 'error'] as $outcome) {
                $sets[] = ['method' => 'tools/call', 'tool' => $tool, 'outcome' => $outcome];
            }
        }

        return $sets;
    }

    /** @return list<array<string, string>> every label set {@see Sli::McpDuration} can carry */
    public static function durationLabels(): array
    {
        return array_map(static fn (string $tool): array => ['tool' => $tool], [...ToolDefinitions::NAMES, self::NONE]);
    }

    private static function tool(?string $tool): string
    {
        return $tool !== null && in_array($tool, ToolDefinitions::NAMES, true) ? $tool : self::NONE;
    }
}
