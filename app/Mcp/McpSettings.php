<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * The installation's MCP settings (§8.24.13): what an owner decided here, and
 * the operator's environment for whatever nobody has.
 *
 * 🛑 Read on every request and never cached: turning MCP off ends every
 * agent's access at its next request (§10.8's `agent_grant` row). It is one
 * row by a unique index.
 */
final readonly class McpSettings
{
    /** The most origins the allowlist holds. */
    public const int MAX_ORIGINS = 50;

    /** @return array{enabled: bool, anonymous: bool, origins: list<string>} the settings in force */
    public function current(): array
    {
        $row = DB::table('mcp_settings')->first(['enabled', 'anonymous', 'origins']);
        $origins = is_string($row?->origins) ? json_decode($row->origins, true) : config('docup.mcp.origins', []);

        return [
            'enabled' => $row?->enabled === null ? config('docup.mcp.enabled') === true : (bool) $row->enabled,
            'anonymous' => $row?->anonymous === null ? config('docup.mcp.anonymous') === true : (bool) $row->anonymous,
            'origins' => is_array($origins) ? array_values(array_filter($origins, is_string(...))) : [],
        ];
    }

    /**
     * Decide them here, audited.
     *
     * @param  list<string>  $origins  each `https://host` or `https://host:port`, and nothing after it
     * @param  string|null  $actorId  raw 16 bytes; null from the operator's shell
     *
     * @throws \InvalidArgumentException when an origin is not one
     */
    public function set(bool $enabled, bool $anonymous, array $origins, ?string $actorId): void
    {
        $origins = array_values(array_unique(array_map(self::origin(...), $origins)));

        if (count($origins) > self::MAX_ORIGINS) {
            throw new \InvalidArgumentException('The allowlist holds '.self::MAX_ORIGINS.' origins.');
        }

        $before = $this->current();
        $after = ['enabled' => $enabled, 'anonymous' => $anonymous, 'origins' => $origins];

        if ($before === $after) {
            return;
        }

        DB::transaction(static function () use ($before, $after, $actorId): void {
            DB::table('mcp_settings')->upsert([[
                'id' => Uuid::toBytes(Uuid::v7()),
                'singleton' => 1,
                'enabled' => $after['enabled'],
                'anonymous' => $after['anonymous'],
                'origins' => json_encode($after['origins'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'updated_at' => now(),
            ]], ['singleton'], ['enabled', 'anonymous', 'origins', 'updated_at']);

            Audit::record(
                action: 'installation.mcp_settings_updated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                actorId: $actorId,
                subjectType: 'mcp_settings',
                reasonCode: $actorId === null ? 'changed_by_operator' : 'changed_by_administrator',
                payload: ['before' => $before, 'after' => $after],
            );
        });
    }

    /** An origin as a browser sends one: lower case, `https`, no path. */
    private static function origin(string $given): string
    {
        $origin = strtolower(rtrim(trim($given), '/'));

        if (strlen($origin) > 255 || preg_match('#^https://[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:[0-9]{1,5})?$#', $origin) !== 1) {
            throw new \InvalidArgumentException($given.' is not an origin. Write it as https://app.example.com.');
        }

        return $origin;
    }
}
