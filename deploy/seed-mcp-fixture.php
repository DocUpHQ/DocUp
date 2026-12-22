<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Fixtures for the MCP conformance job (§8.24.19), run by deploy/verify-mcp.sh
|------------------------------------------------------------------------------
| One organisation whose agents may read what it exposes, with three projects:
| a public one, one for members only, and one nobody exposed. A second
| organisation with agents on proves a token stops at its own endpoint. A
| reader who is a member, and an administrator's API token to approve the
| application with.
|
| Prints JSON on standard output for tests/Conformance/mcp-client.mjs. The
| password and the tokens are random and belong to this disposable database.
|
| 🛑 It publishes through the real Publisher and indexes through the real
| Indexer, as SearchFixture does, so what the client reads is what a build
| leaves. It writes rows, so it refuses any database but the test one.
*/

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\Scope;
use App\Mcp\AgentAccess;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Search\Indexer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\SearchFixture;

// Every `use` above the bootstrap: seed-edge-fixture.php says why.
require __DIR__.'/../vendor/autoload.php';

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'docup_test') {
    fwrite(STDERR, "seed-mcp: refusing to write to a database that is not docup_test\n");
    exit(1);
}

$context = $app->make(OrganisationContext::class);
$public = new SearchFixture($context, 'conf');
$members = $public->sibling('confm');
$hidden = $public->sibling('confh');

// 40 KiB of prose, so that one page needs a second call (§8.24.5's 32 KiB).
$long = implode('', array_map(
    static fn (int $n): string => '<h2 id="part-'.$n.'">Part '.$n.'</h2><p>'.str_repeat('Kestrel reference text, part '.$n.'. ', 60).'</p>',
    range(1, 24),
));

foreach ([[$public, 'open'], [$members, 'membersonly'], [$hidden, 'unexposed']] as [$fixture, $word]) {
    $version = $fixture->version('v1');
    $fixture->publish($version, [
        'html/index.html' => '<html><body><main><h1 id="home">Home</h1><p>Kestrel '.$word.' documentation.</p></main></body></html>',
        'html/guide.html' => '<html><body><main><h1 id="guide">Guide</h1><p>Start here.</p><h2 id="install">Install</h2><p>Install kestrel '.$word.' with pip.</p><pre><code>pip install kestrel</code></pre></main></body></html>',
        'html/long.html' => '<html><body><main><h1 id="long">Long</h1>'.$long.'</main></body></html>',
    ]);
    $fixture->channels(default: $version, stable: $version, latest: $version);
    DB::table('project_version_manifests')->where('id', $version->published_manifest_id)->update([
        'nav_json' => json_encode(['nodes' => [
            ['title' => 'Guide', 'href' => 'guide.html', 'children' => [['title' => 'Install', 'href' => 'guide.html#install']]],
            ['title' => 'Long', 'href' => 'long.html'],
        ]], JSON_THROW_ON_ERROR),
    ]);
}

DB::table('projects')->where('id', $members->project->id)->update(['visibility' => 'members']);
Cache::flush();

$context->spanAllOrganisations();
$access = $app->make(AgentAccess::class);
$organisation = $public->organisation;
$other = Organisation::query()->create(['name' => 'Other Co', 'slug' => 'conf-other-'.bin2hex(random_bytes(4))]);
$access->setOrganisation($organisation, 'opt_in', null);
$access->setOrganisation($other, 'opt_in', null);

foreach ([$public, $members] as $fixture) {
    $access->setProject(Project::withoutGlobalScopes()->findOrFail($fixture->project->id), 'exposed', null);
}

foreach ([$public, $members, $hidden] as $fixture) {
    $app->make(Indexer::class)->indexProject(Project::withoutGlobalScopes()->findOrFail($fixture->project->id));
}

$password = bin2hex(random_bytes(12)).'Aa1!';
$people = [];

foreach (['reader' => Role::OrgMember, 'administrator' => Role::OrgAdmin] as $name => $role) {
    $people[$name] = User::query()->create([
        'name' => 'Conformance '.$name,
        'email' => $name.'-'.bin2hex(random_bytes(4)).'@example.test',
        'password' => $password,
    ]);
    $people[$name]->forceFill(['email_verified_at' => now()])->save();
    $app->make(RoleAssignments::class)->grant(
        user: $people[$name],
        role: $role,
        scope: Scope::Organisation,
        scopeId: $organisation->id,
        organisationId: $organisation->id,
        source: 'manual',
    );
}

$context->for($organisation->id);
[, $token] = $app->make(ApiTokens::class)->mint(
    user: $people['administrator'],
    organisation: $organisation,
    name: 'mcp-conformance',
    capabilities: [Capability::OrganisationView, Capability::OrganisationUpdate],
);

echo json_encode([
    'origin' => 'https://docup.test',
    'client_id' => 'https://agent.mcp-client.test/client.json',
    'redirect_uri' => 'http://127.0.0.1:8976/callback',
    'organisation' => $organisation->slug,
    'other_organisation' => $other->slug,
    // One host for the three: a sibling is mounted under its own slug.
    'public' => ['slug' => $public->project->slug, 'root' => 'https://'.$public->host.'/en/v1/'],
    'members' => ['slug' => $members->project->slug, 'root' => 'https://'.$members->host.'/'.$members->project->slug.'/en/v1/'],
    'hidden' => ['slug' => $hidden->project->slug, 'root' => 'https://'.$hidden->host.'/'.$hidden->project->slug.'/en/v1/'],
    'reader' => ['email' => $people['reader']->email, 'password' => $password],
    'api_token' => $token,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
