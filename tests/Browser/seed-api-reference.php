<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| The fixture for tests/Browser/api-reference.test.mjs (§8.23)
|------------------------------------------------------------------------------
|
| One public project whose only content is two API references: the three-file
| petstore from tests/Fixtures/openapi, and a hostile document whose every
| description carries script, event-handler and javascript: payloads. It is
| served at the project's own default subdomain, and the script prints one
| line of JSON naming it.
|
| The script writes rows, so it is for a disposable stack: CI's edge job, or a
| development stack. Never run it against an installation people use.
|
| 🛑 Every `use` comes before the bootstrap, as in deploy/seed-edge-fixture.php.
*/

use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Projects\ApiReferenceSettings;
use App\Search\Indexer;
use App\Support\Origins;
use App\Support\Uuid;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

app(OrganisationContext::class)->spanAllOrganisations();

$suffix = bin2hex(random_bytes(4));
$fixtures = __DIR__.'/../Fixtures/openapi';

$organisation = Organisation::query()->create([
    'name' => 'API Reference Check '.$suffix,
    'slug' => 'openapi-'.$suffix,
]);

app(OrganisationContext::class)->for($organisation->id);

$project = new Project;
$project->forceFill([
    'organisation_id' => $organisation->id,
    'slug' => 'api-'.$suffix,
    'name' => 'API Reference Check',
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

$project->forceFill(['default_version_id' => $version->id])->save();

$host = $project->slug.'.'.Origins::normalise((string) config('docup.origins.docs'));
$domainId = Uuid::v7();

DB::table('domains')->insert([
    'id' => $domainId,
    'organisation_id' => $organisation->id,
    'host' => $host,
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

// Every place a document holds Markdown, each carrying the three payloads.
$payload = '<script>window.__docupPwned = 1</script><img src=x onerror="window.__docupPwned = 2">'
    .'[click](javascript:window.__docupPwned=3)';

$hostile = [
    'openapi' => '3.1.0',
    'info' => ['title' => 'Hostile', 'version' => '1', 'description' => $payload],
    'tags' => [['name' => 'things', 'description' => $payload]],
    'paths' => [
        '/things/{id}' => [
            'get' => [
                'operationId' => 'getThing',
                'summary' => 'Get a thing',
                'description' => $payload,
                'tags' => ['things'],
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'description' => $payload, 'schema' => ['type' => 'string']]],
                'responses' => ['200' => ['description' => $payload, 'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'description' => $payload,
                    'properties' => ['name' => ['type' => 'string', 'description' => $payload]],
                ]]]]],
            ],
        ],
    ],
];

$archive = sys_get_temp_dir().'/docup-openapi-'.$suffix.'.tar';
$tar = new PharData($archive);
$tar->addFromString('openapi/petstore.yaml', (string) file_get_contents($fixtures.'/petstore/petstore.yaml'));
$tar->addFromString('openapi/paths/pets.yaml', (string) file_get_contents($fixtures.'/petstore/paths/pets.yaml'));
$tar->addFromString('openapi/schemas/pet.yaml', (string) file_get_contents($fixtures.'/petstore/schemas/pet.yaml'));
$tar->addFromString('openapi/hostile.json', (string) json_encode($hostile, JSON_UNESCAPED_SLASHES));
// The same two documents again, drawn by Swagger UI through §8.23.4's
// per-reference override, the petstore with "Try it out" allowed for one
// origin (§8.23.7).
$tar->addFromString('openapi/swagger.yaml', (string) file_get_contents($fixtures.'/petstore/petstore.yaml'));
$tar->addFromString('openapi/hostile-swagger.json', (string) json_encode($hostile, JSON_UNESCAPED_SLASHES));
unset($tar);

$outcome = app(Publisher::class)->publishUpload($version, $archive);
unlink($archive);

$component = (string) $outcome->build?->component_id;
$settings = app(ApiReferenceSettings::class);
$settings->setOverride($project, $component, 'swagger', 'swagger_ui', null);
$settings->setOverride($project, $component, 'hostile-swagger', 'swagger_ui', null);
$settings->setTryItOut($project, $component, 'swagger', ['https://api.example.com'], null);

app(Indexer::class)->indexProject($project->refresh());

echo json_encode([
    'host' => $host,
    'organisation' => $organisation->slug,
    'project' => $project->slug,
    'petstore' => '/en/latest/openapi/petstore/',
    'hostile' => '/en/latest/openapi/hostile/',
    'swagger' => '/en/latest/openapi/swagger/',
    'hostile_swagger' => '/en/latest/openapi/hostile-swagger/',
]), "\n";
