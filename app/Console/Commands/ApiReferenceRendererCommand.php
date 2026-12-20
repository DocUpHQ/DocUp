<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Project;
use App\Models\User;
use App\Projects\ApiReferenceSettings;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:api-references:renderer` — §8.23.4's renderer from the host, beside
 * the dashboard's page and API v3's routes, through the same service, so the
 * same rules and the same audit row.
 *
 * With no renderer it lists the project's references and the renderer each
 * is drawn by. With one, it sets the project's default, or with `--reference`
 * that reference's override; `inherit` clears an override.
 */
final class ApiReferenceRendererCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:api-references:renderer
        {project : The project, as organisation/project or UUID}
        {renderer? : redoc, swagger_ui, or inherit to clear a reference\'s own choice}
        {--reference= : One reference, as <component key>/<name>; without it, the project\'s default}
        {--as= : The e-mail of the person making the change (required to change it)}
        {--json : With no renderer, print the listing as JSON}';

    protected $description = 'List or choose the viewer that draws a project\'s API references';

    /** List the references and their viewers, or set the default or one reference's. */
    public function handle(ApiReferenceSettings $settings, OrganisationContext $context): int
    {
        $project = $this->resolveProject($context, (string) $this->argument('project'));

        if (! $project instanceof Project) {
            return self::FAILURE;
        }

        $context->for($project->organisation_id);
        $renderer = $this->argument('renderer');

        if (! is_string($renderer) || $renderer === '') {
            if ($this->option('json') === true) {
                $this->line((string) json_encode($settings->describe($project), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }

            $this->table(
                ['Reference', 'Component', 'Versions', 'Viewer'],
                array_map(static fn (array $row): array => [
                    $row['name'],
                    $row['component_key'],
                    implode(', ', $row['versions']),
                    $row['effective_renderer'].($row['renderer'] === null ? ' (project default)' : ''),
                ], $settings->references($project)),
            );
            $this->line('Project default: '.$settings->defaultFor($project));

            return self::SUCCESS;
        }

        $email = $this->option('as');
        $actor = is_string($email) && $email !== '' ? $this->resolveUser($email) : null;

        if (! $actor instanceof User) {
            $this->components->error('name the person making the change with --as (an existing account)');

            return self::FAILURE;
        }

        if ($renderer !== 'inherit' && ! in_array($renderer, ApiReferenceSettings::RENDERERS, true)) {
            $this->components->error('the viewer is one of: '.implode(', ', ApiReferenceSettings::RENDERERS).', or inherit');

            return self::FAILURE;
        }

        $reference = $this->option('reference');

        if (! is_string($reference) || $reference === '') {
            if ($renderer === 'inherit') {
                $this->components->error('inherit clears one reference\'s choice; name it with --reference');

                return self::FAILURE;
            }

            $settings->setDefault($project, $renderer, $actor->id);
            $this->components->info('the project\'s references are now drawn by '.$renderer);

            return self::SUCCESS;
        }

        foreach ($settings->references($project) as $row) {
            if ($reference === $row['component_key'].'/'.$row['name']) {
                $settings->setOverride($project, Uuid::toBytes($row['component']), $row['name'], $renderer === 'inherit' ? null : $renderer, $actor->id);
                $this->components->info($reference.' is now drawn by '.($renderer === 'inherit' ? 'the project default' : $renderer));

                return self::SUCCESS;
            }
        }

        $this->components->error('no published version of this project has the reference '.$reference);

        return self::FAILURE;
    }
}
