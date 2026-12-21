<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| The fixture for tests/Browser/agent-consent.test.mjs (RM-362)
|------------------------------------------------------------------------------
|
| An organisation that lets AI agents connect, one member of it with a password
| made for this run, and one registered application that may return to the
| loopback interface. It prints one line of JSON, which the browser test reads
| from its own pipe, so the password never reaches a CI log.
|
| 🛑 The password is random per run and never committed (CLAUDE.md rule 6).
| The script writes rows and turns MCP on for the whole installation, so it is
| for a disposable stack: CI's edge job, or a development stack. Never run it
| against an installation people use.
|
| 🛑 Every `use` comes before the bootstrap, as in deploy/seed-edge-fixture.php,
| which records what moving the `require` above them broke.
*/

use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\Scope;
use App\Mcp\McpSettings;
use App\Models\Organisation;
use App\Models\User;
use App\OAuth\RegisteredClients;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$suffix = bin2hex(random_bytes(4));
$password = bin2hex(random_bytes(16));

$organisation = Organisation::query()->create([
    'name' => 'Browser Agents '.$suffix,
    'slug' => 'agents-'.$suffix,
]);
DB::table('organisations')->where('id', $organisation->id)->update(['agent_access' => 'opt_out']);

$person = User::query()->create([
    'name' => 'Browser Reader',
    'email' => 'agents-'.$suffix.'@example.com',
    'password' => Hash::make($password),
]);
app(RoleAssignments::class)->grant(user: $person, role: Role::OrgMember, scope: Scope::Organisation, scopeId: $organisation->id, organisationId: $organisation->id, source: 'manual');

$settings = app(McpSettings::class);
$settings->set(true, $settings->current()['anonymous'], $settings->current()['origins'], null);

$name = 'Browser Agent '.$suffix;
$client = app(RegisteredClients::class)->create($organisation, $name, ['http://127.0.0.1/callback'], false, null)['client'];

echo json_encode([
    'email' => $person->email,
    'password' => $password,
    'organisation' => $organisation->name,
    'application' => $name,
    'client' => $client->id,
    'resource' => 'https://'.config('docup.origins.app').'/mcp/'.$organisation->slug,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
