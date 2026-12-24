<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| The fixture for tests/Browser/dashboard-contrast.test.mjs (RM-74)
|------------------------------------------------------------------------------
|
| One organisation, one organisation admin with a password made for this run,
| and one project with a version, so that every project page has something to
| render. It prints one line of JSON, which the browser test reads from its own
| pipe, so the password never reaches a CI log.
|
| It also issues one open invitation, whose code reaches only the test's pipe.
|
| An admin rather than a member: the project's settings pages (access, theme,
| reader chrome, search, analytics) answer 404 to anyone who cannot manage the
| project, and a contrast sweep that skipped them would check the pages with
| the least on them.
|
| 🛑 The password is random per run and never committed (CLAUDE.md rule 6).
| The script writes rows, so it is for a disposable stack: CI's edge job, or a
| development stack. Never run it against an installation people use.
|
| 🛑 Every `use` comes before the bootstrap, as in deploy/seed-edge-fixture.php,
| which records what moving the `require` above them broke.
*/

use App\Artifacts\Publisher;
use App\Audit\AuditExports;
use App\Auth\Invitations;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Domains\Domains;
use App\Enums\McpPrincipalKind;
use App\Mcp\AgentUsage;
use App\Mcp\McpCall;
use App\Mcp\McpPrincipal;
use App\Mcp\Protocol;
use App\Models\Build;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Notifications\NotificationEvent;
use App\Organisations\Teams;
use App\Search\Indexer;
use App\Support\Origins;
use App\Support\Uuid;
use App\Webhooks\Outgoing\Endpoints;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

app(OrganisationContext::class)->spanAllOrganisations();

$suffix = bin2hex(random_bytes(4));
$password = bin2hex(random_bytes(16));

$organisation = Organisation::query()->create([
    'name' => 'Contrast Sweep '.$suffix,
    'slug' => 'contrast-'.$suffix,
]);

$person = User::query()->create([
    'name' => 'Contrast Sweep',
    'email' => 'contrast-'.$suffix.'@example.com',
    'password' => Hash::make($password),
]);

DB::table('role_assignments')->insert([
    'id' => Uuid::toBytes(Uuid::v7()),
    'organisation_id' => $organisation->id,
    'subject_type' => 'user',
    'subject_id' => $person->id,
    'scope_type' => 'organisation',
    'scope_id' => $organisation->id,
    'role' => Role::OrgAdmin->value,
    'source' => 'manual',
    'created_at' => now(),
    'updated_at' => now(),
]);

// And the security administrator's role, for the audit export page: 404 to
// everyone else (§8.13.2). One of each state, so every line it can show is swept.
DB::table('role_assignments')->insert([
    'id' => Uuid::v7(),
    'organisation_id' => null,
    'subject_type' => 'user',
    'subject_id' => $person->id,
    'scope_type' => 'installation',
    'scope_id' => null,
    'role' => Role::InstallationSecurityAdmin->value,
    'source' => 'manual',
    'created_at' => now(),
    'updated_at' => now(),
]);

// And the owner's, for the installation's organisations and health pages
// (RM-321). One person holding both roles would be a finding of
// the separation-of-duty check on a real installation; here it lets one
// signed-in sweep reach every installation page.
DB::table('role_assignments')->insert([
    'id' => Uuid::v7(),
    'organisation_id' => null,
    'subject_type' => 'user',
    'subject_id' => $person->id,
    'scope_type' => 'installation',
    'scope_id' => null,
    'role' => Role::InstallationOwner->value,
    'source' => 'manual',
    'created_at' => now(),
    'updated_at' => now(),
]);

foreach (['pending', 'ndjson', 'failed'] as $state) {
    Storage::disk(AuditExports::DISK)->put(Uuid::toText(Uuid::v7()).'.'.$state, '');
}

$project = new Project;
$project->forceFill([
    'organisation_id' => $organisation->id,
    'slug' => 'handbook-'.$suffix,
    'name' => 'Contrast Handbook',
    'visibility' => 'public',
])->save();

$version = new ProjectVersion;
$version->forceFill([
    'organisation_id' => $organisation->id,
    'project_id' => $project->id,
    'slug' => 'latest',
    'kind' => 'channel',
    'language' => 'en',
    'visibility' => 'public',
])->save();

// A second version, so the reader's version menu has something to switch to.
$older = $version->replicate()->forceFill(['id' => Uuid::v7(), 'slug' => 'v1', 'kind' => 'release']);
$older->save();

// SPEC 8.6.14: an explicit stored pointer, never derived.
$project->forceFill(['default_version_id' => $version->id])->save();

// An open invitation, so the acceptance page renders for a guest: an unknown
// code is a 404, and the page has its own dark scheme to check.
[, $invitation] = app(Invitations::class)->issue($organisation, 'invited-'.$suffix.'@example.com', Role::OrgMember, $person);

// And a published page at the project's own address, with DocUp's version menu
// and search on it, for tests/Browser/reader-chrome.test.mjs.
$domainId = Uuid::v7();
$readerHost = $project->slug.'.'.Origins::normalise((string) config('docup.origins.docs'));

DB::table('domains')->insert([
    'id' => $domainId,
    'organisation_id' => $organisation->id,
    'host' => $readerHost,
    'kind' => 'default_subdomain',
    'state' => 'active',
    'verified_at' => now(),
    'created_at' => now(),
    'updated_at' => now(),
]);

DB::table('domain_mounts')->insert([
    'id' => Uuid::v7(),
    'organisation_id' => $organisation->id,
    'domain_id' => $domainId,
    'project_id' => $project->id,
    'path_prefix' => '',
    'mode' => 'canonical',
    'mount_exposure' => 'inherit',
    'position' => 0,
    'created_at' => now(),
    'updated_at' => now(),
]);

$archive = sys_get_temp_dir().'/docup-chrome-'.$suffix.'.tar';
$tar = new PharData($archive);
$tar->addFromString('html/index.html', '<!doctype html><html lang="en"><head><title>Handbook</title></head><body><main><h1>Handbook</h1>'
    .'<h2 id="install">Install</h2><p>How to install the handbook, and what to do next.</p></main></body></html>');
unset($tar);

foreach ([$version, $older] as $published) {
    app(Publisher::class)->publishUpload($published, $archive);
}

unlink($archive);
app(Indexer::class)->indexProject($project->refresh());

// A domain of the organisation's own, still waiting for its DNS record, so the
// project's Domains page is swept with the record to publish on it (§8.10.8).
// `.example` never resolves, and nothing here looks it up.
$custom = app(Domains::class)->add($organisation->id, 'docs.contrast-'.$suffix.'.example', 'custom', $person->id);
app(Domains::class)->mount(domain: $custom, project: $project, actorId: $person->id);

// §8.24.14: an agent's calls, so the Usage page is swept with its tables on it.
$agent = new McpPrincipal(McpPrincipalKind::ReaderIdentity, $organisation->id, 'oauth_grant:'.str_repeat('0', 32), userId: $person->id, client: 'https://agent.contrast.example/client.json');

foreach (['search', 'fetch', 'fetch'] as $tool) {
    $call = new McpCall($organisation, $agent, Protocol::LATEST);
    $call->tally->about($project->id);
    $call->tally->found(1);
    app(AgentUsage::class)->record(new Request, $call, $tool, false, 20_480);
}

// RM-750: a team and a webhook endpoint, so each has its own page swept.
$team = app(Teams::class)->create($organisation->id, 'Writers', 'writers', $person->id);
[$endpoint] = app(Endpoints::class)->create($organisation->id, 'https://hooks.example.com/docup', [NotificationEvent::BuildFailed->value], actorId: $person->id);

// One of the two builds the uploads above made, for the build's own page.
$build = Build::query()->where('project_version_id', $version->id)->latest('created_at')->firstOrFail();

echo json_encode([
    'reader' => $readerHost,
    'email' => $person->email,
    'password' => $password,
    'organisation' => ['slug' => $organisation->slug],
    'project' => ['slug' => $project->slug],
    'build' => bin2hex($build->id),
    'invitation' => $invitation,
    'team' => $team->slug,
    'webhook' => $endpoint->uuid,
], JSON_THROW_ON_ERROR), "\n";
