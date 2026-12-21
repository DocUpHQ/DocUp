<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Mcp\AgentAccess;
use Illuminate\Support\Facades\DB;

/**
 * §8.24.18: "`docup:doctor` MUST report MCP enabled with anonymous access."
 *
 * Off is a pass: it is the shipped state. On is a pass that says how many
 * organisations let agents in. On with anonymous access is a warning, because
 * it means anybody's agent, with no sign-in at all, can read the public pages
 * of every exposed project, and an operator should have chosen that rather
 * than inherited it.
 */
final class McpCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        if (! AgentAccess::installationEnabled()) {
            $report->pass('MCP server', 'off (DOCUP_MCP_ENABLED); no AI agent can connect', 'SPEC 8.24.1');

            return;
        }

        $open = (int) DB::table('organisations')->whereNull('deleted_at')->where('agent_access', '!=', 'off')->count();
        $summary = 'on; '.$open.' organisation'.($open === 1 ? '' : 's').' let agents in';

        if (AgentAccess::anonymousAllowed()) {
            $report->warn(
                'MCP server',
                $summary.'. Anonymous access is on (DOCUP_MCP_ANONYMOUS): any agent, with no sign-in, can read the public pages of exposed projects.',
                'SPEC 8.24.18',
            );

            return;
        }

        $report->pass('MCP server', $summary, 'SPEC 8.24.1');
    }
}
