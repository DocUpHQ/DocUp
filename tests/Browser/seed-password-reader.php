<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| The fixture for tests/Browser/password-reader.test.mjs (RM-25)
|------------------------------------------------------------------------------
|
| One public project whose `latest` version is published and gated by a
| password binding (§8.12.23's case (b): the project's existence is public,
| and only its content needs a credential). It is mounted on a default
| subdomain of the documentation apex. The script prints one line of JSON,
| which the browser test reads from its own pipe, so the password never
| reaches a CI log. It also gives the documentation host and the dashboard
| host a development certificate, because the journey is https throughout.
|
| The same rows PasswordSignInTest builds, made here through the same
| services, because that test's kernel-level journey is what this one repeats
| in a browser.
|
| 🛑 The password is random per run and never committed (CLAUDE.md rule 6).
| The script writes rows and publishes an artifact, so it is for a disposable
| stack: CI's edge job, or a development stack. Never run it against an
| installation people use.
|
| 🛑 Every `use` comes before the bootstrap, as in deploy/seed-edge-fixture.php,
| which records what moving the `require` above them broke.
*/

use App\Access\ReaderPolicies;
use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use App\Tls\CertificateStore;
use App\Tls\DevelopmentCertificateSource;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$context = app(OrganisationContext::class);
$context->spanAllOrganisations();

$suffix = bin2hex(random_bytes(4));
$password = bin2hex(random_bytes(16));
$slug = 'pwbrowser-'.$suffix;
$apex = (string) config('docup.origins.docs');

$organisation = Organisation::query()->create([
    'name' => 'Browser Passworded '.$suffix,
    'slug' => 'pworg-'.$suffix,
]);

$context->for($organisation->id);

$project = Project::query()->create([
    'slug' => $slug,
    'name' => 'The Passworded Manual',
    'visibility' => 'public',
]);

$version = new ProjectVersion;
$version->forceFill([
    'organisation_id' => $organisation->id,
    'project_id' => $project->id,
    'slug' => 'latest',
    'kind' => 'channel',
    'language' => 'en',
    'visibility' => 'public',
])->save();

$project->forceFill(['default_version_id' => $version->id])->save();

// §8.10.4: an installation-owned apex needs no proof of control, so a default
// subdomain serves at once. §8.10.2: the first mount is canonical.
$domainId = Uuid::v7();

DB::table('domains')->insert([
    'id' => $domainId,
    'organisation_id' => $organisation->id,
    'host' => $slug.'.'.$apex,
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

// One page, with a marker the test reads once the reader is through.
$archive = sys_get_temp_dir().'/docup-pwbrowser-'.$suffix.'.tar';
$tar = new PharData($archive);
$tar->addFromString('html/index.html', "<!doctype html><html><head><title>Inside</title></head>\n"
    .'<body><p>PASSWORDED-READER-MARKER</p></body></html>'."\n");
unset($tar);

app(Publisher::class)->publishUpload($version, $archive);
unlink($archive);

$operator = User::query()->create([
    'name' => 'Browser Passworded Operator',
    'email' => 'pwop-'.$suffix.'@example.test',
    'password' => bin2hex(random_bytes(16)),
]);

$context->spanAllOrganisations();

$bindings = app(Bindings::class);

// The plaintext goes in and only the Argon2id hash is stored (Bindings::secretsFor()).
$bindingId = $bindings->create(
    scopeType: 'project',
    scopeId: $project->id,
    type: 'password',
    name: 'The client portal',
    config: ['hint' => 'Ask your account manager.'],
    secrets: ['password' => $password],
    organisationId: $organisation->id,
);

$bindings->transition($bindingId, BindingState::Verifying);
$bindings->probe($bindingId);
$bindings->recordTestLogin($bindingId, $operator->id);
$bindings->transition($bindingId, BindingState::Active);

$context->for($organisation->id);

$policies = app(ReaderPolicies::class);
$policies->createFor($project, allowNetworkOnlyAccess: false);
$policies->addRule(
    project: $project,
    label: 'holders of the password',
    allow: true,
    requirement: ['leaf' => 'binding', 'binding_id' => Uuid::toText($bindingId)],
    versionSlugs: ['latest'],
    actorId: $operator->id,
);

/*
 * 🛑 The journey is https throughout (ReaderHandoff), so the edge must answer
 * TLS for both hosts. Caddy asks DocUp's certificate store at handshake
 * (§8.10.14) and would otherwise fall back to on-demand ACME, which cannot
 * issue for a `.localhost` name. So each host gets a certificate from the
 * development source, which refuses to run outside `local` and `testing`.
 * The edge then serves it through the same path as a real certificate.
 */
$certificates = app(CertificateStore::class);
$development = new DevelopmentCertificateSource((string) app()->environment());

foreach ([$slug.'.'.$apex, (string) config('docup.origins.app')] as $host) {
    if ($certificates->activeFor($host) === null) {
        $certificates->store($host, $development->issue($host), $development->kind());
    }
}

// The routing snapshot and the access decisions are cached; the rows above are
// new, so nothing cached may answer for them.
Cache::flush();

echo json_encode([
    'host' => $slug.'.'.$apex,
    'password' => $password,
], JSON_THROW_ON_ERROR), "\n";
