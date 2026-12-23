<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Exceptions\McpError;

/**
 * A catalogue that offers nothing: the server's shape before its tools, and
 * what a test of the transport alone runs against.
 */
final readonly class EmptyCatalogue implements McpCatalogue
{
    public function tools(): array
    {
        return [];
    }

    public function callTool(string $name, array $arguments, McpCall $call): array
    {
        throw McpError::invalidParams('Unknown tool.');
    }

    public function resources(?string $cursor, McpCall $call): array
    {
        return ['resources' => []];
    }

    public function templates(McpCall $call): array
    {
        return [];
    }

    public function readResource(string $uri, McpCall $call): array
    {
        throw McpError::notFound();
    }
}
