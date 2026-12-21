<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Enums\McpPrincipalKind;
use App\Exceptions\McpError;
use App\Mcp\Cursors;
use App\Mcp\McpCall;
use App\Mcp\McpPrincipal;
use App\Mcp\Protocol;
use App\Models\Organisation;
use App\Support\Uuid;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 mcp-007, §8.24.5: a cursor is good for the principal, organisation,
 * purpose and query it was issued for, and for nothing else.
 *
 * A cursor that travelled would let one principal page through another's
 * results, or turn a narrow query's offset into a probe of a wider one.
 * Feature, not unit, because the key derives from `app.key`.
 */
final class McpCursorBindingTest extends TestCase
{
    public function test_a_cursor_reads_back_for_its_own_principal_and_query(): void
    {
        $call = $this->mcpCall('reader_token:aa');

        $this->assertSame(64, Cursors::offset(Cursors::issue($call, 'search', 'q', 64), $call, 'search', 'q'));
        $this->assertSame(0, Cursors::offset(null, $call, 'search', 'q'));
    }

    public function test_another_principal_cannot_replay_it(): void
    {
        $organisation = $this->organisation();
        $cursor = Cursors::issue($this->mcpCall('reader_token:aa', $organisation), 'search', 'q', 8);

        $this->assertRefused(fn () => Cursors::offset($cursor, $this->mcpCall('reader_token:bb', $organisation), 'search', 'q'));
        $this->assertRefused(fn () => Cursors::offset($cursor, $this->mcpCall('anonymous', $organisation), 'search', 'q'));
    }

    public function test_another_query_purpose_or_organisation_cannot_replay_it(): void
    {
        $organisation = $this->organisation();
        $call = $this->mcpCall('anonymous', $organisation);
        $cursor = Cursors::issue($call, 'search', 'q', 8);

        $this->assertRefused(fn () => Cursors::offset($cursor, $call, 'search', 'another query'));
        $this->assertRefused(fn () => Cursors::offset($cursor, $call, 'resources', 'q'));
        $this->assertRefused(fn () => Cursors::offset($cursor, $this->mcpCall('anonymous'), 'search', 'q'));
    }

    public function test_a_forged_or_altered_cursor_is_refused(): void
    {
        $call = $this->mcpCall('anonymous');
        [, $mac] = explode('.', Cursors::issue($call, 'search', 'q', 8));

        foreach (['', '.', '8', 'OQ.'.$mac, 'MTAw.'.$mac, 'OA.'.$mac.'x', "OA.\u{0}", 'OA==.'.$mac] as $forged) {
            $this->assertRefused(fn () => Cursors::offset($forged, $call, 'search', 'q'), $forged);
        }
    }

    private function assertRefused(\Closure $attempt, string $label = ''): void
    {
        try {
            $attempt();
            $this->fail('a cursor was accepted where it must be refused: '.$label);
        } catch (McpError $error) {
            $this->assertSame((int) AbuseCorpus::expect('mcp-007'), $error->rpcCode, $label);
            $this->assertSame('Invalid cursor.', $error->getMessage(), $label);
        }
    }

    private function mcpCall(string $subject, ?Organisation $organisation = null): McpCall
    {
        $organisation ??= $this->organisation();

        return new McpCall(
            $organisation,
            new McpPrincipal(McpPrincipalKind::Anonymous, $organisation->id, $subject),
            Protocol::LATEST,
        );
    }

    private function organisation(): Organisation
    {
        // Never saved: the cursor key reads only the id.
        return (new Organisation)->forceFill(['id' => Uuid::v7()]);
    }
}
