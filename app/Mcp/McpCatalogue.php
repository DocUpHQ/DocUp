<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Exceptions\McpError;

/**
 * The tools and resources an MCP server offers (§8.24.5), behind the
 * dispatcher.
 *
 * §8.24.4: "It offers `tools` and `resources` and nothing else." Every method
 * here reads; none changes anything in DocUp.
 */
interface McpCatalogue
{
    /**
     * Every tool, in its fixed order, as `tools/list` lists them.
     *
     * @return list<array<string, mixed>>
     */
    public function tools(): array;

    /**
     * Run one tool for a call.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> the `CallToolResult`
     *
     * @throws McpError
     */
    public function callTool(string $name, array $arguments, McpCall $call): array;

    /**
     * One page of the principal's resources.
     *
     * @return array{resources: list<array<string, mixed>>, nextCursor?: string}
     *
     * @throws McpError
     */
    public function resources(?string $cursor, McpCall $call): array;

    /**
     * The resource templates.
     *
     * @return list<array<string, mixed>>
     */
    public function templates(McpCall $call): array;

    /**
     * Read one resource.
     *
     * @return array<string, mixed> the `ReadResourceResult`
     *
     * @throws McpError
     */
    public function readResource(string $uri, McpCall $call): array;
}
