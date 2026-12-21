<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/**
 * One of several processes that count agent calls at the same time, for
 * AgentUsageRollupTest.
 *
 * Arguments: the organisation and the person as hex, and how many calls. Reads
 * its database from the environment the test hands it, and refuses any but a
 * test one.
 */

use App\Enums\McpPrincipalKind;
use App\Mcp\AgentUsage;
use App\Mcp\McpCall;
use App\Mcp\McpPrincipal;
use App\Mcp\Protocol;
use App\Models\Organisation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
    fwrite(STDERR, 'not a test database');
    exit(2);
}

[, $organisationId, $userId, $calls] = $_SERVER['argv'];
$organisation = Organisation::query()->findOrFail(hex2bin($organisationId));
$principal = new McpPrincipal(McpPrincipalKind::ReaderIdentity, $organisation->id, 'oauth_grant:'.$userId, userId: (string) hex2bin($userId), client: 'https://agent.example.test/client.json');

for ($i = 0; $i < (int) $calls; $i++) {
    $call = new McpCall($organisation, $principal, Protocol::LATEST);
    $call->tally->found(2);
    $app->make(AgentUsage::class)->record(new Request, $call, 'list_projects', false, 10);
}
