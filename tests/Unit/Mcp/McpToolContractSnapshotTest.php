<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\ToolDefinitions;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.24.5: the tools' "names and arguments are a public interface under
 * §8.1.11 from 1.0."
 *
 * The committed snapshot is the interface. A change to a name, an argument,
 * a schema or an annotation fails here, and the fix is to change the snapshot
 * in the same commit, which is a change somebody has to choose and a reviewer
 * can see.
 */
final class McpToolContractSnapshotTest extends TestCase
{
    public function test_the_tools_match_the_committed_snapshot(): void
    {
        $snapshot = (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/mcp/tools.json');

        $this->assertSame(
            json_decode($snapshot, true),
            json_decode((string) json_encode(ToolDefinitions::all()), true),
            'the MCP tool contract changed; update tests/Fixtures/mcp/tools.json deliberately',
        );
    }

    public function test_the_tools_are_the_five_named_in_their_fixed_order(): void
    {
        $this->assertSame(['search', 'fetch', 'list_projects', 'list_versions', 'get_outline'], array_column(ToolDefinitions::all(), 'name'));
    }
}
