<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Mcp\AgentAccess;
use App\Mcp\AgentAccessView;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * `docup:agents` — §8.24.1's organisation and project levels of agent access
 * from the host, beside the dashboard's pages and API v3's routes, through the
 * same service, so the same rules and the same audit row.
 *
 * With an organisation it shows or sets that organisation's access; with
 * `--project` it shows or sets that project's exposure.
 */
final class AgentAccessCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:agents
        {organisation : The organisation, by slug or UUID}
        {--access= : The organisation\'s agent access: off, opt_in or opt_out}
        {--project= : One project of the organisation, by slug}
        {--exposure= : With --project, its exposure: inherit, exposed or hidden}
        {--as= : The e-mail of the person making the change (required to change it)}
        {--json : Print the setting as JSON}';

    protected $description = 'Show or set whether AI agents may read an organisation\'s or a project\'s documentation';

    /** Show the organisation's access or a project's exposure, or change one. */
    public function handle(AgentAccess $access, AgentAccessView $view, OrganisationContext $context): int
    {
        $organisation = $this->resolveOrganisation($context, (string) $this->argument('organisation'));

        if (! $organisation instanceof Organisation) {
            return self::FAILURE;
        }

        $context->for($organisation->id);
        $projectSlug = $this->option('project');
        $project = null;

        if (is_string($projectSlug) && $projectSlug !== '') {
            $project = Project::query()->where('slug', $projectSlug)->first();

            if (! $project instanceof Project) {
                $this->components->error('no project '.$projectSlug.' in '.$organisation->slug);

                return self::FAILURE;
            }
        }

        $change = $project instanceof Project ? $this->option('exposure') : $this->option('access');

        if (is_string($change) && $change !== '') {
            $email = $this->option('as');
            $actor = is_string($email) && $email !== '' ? $this->resolveUser($email) : null;

            if (! $actor instanceof User) {
                $this->components->error('name the person making the change with --as (an existing account)');

                return self::FAILURE;
            }

            try {
                $project instanceof Project
                    ? $access->setProject($project, $change, $actor->id)
                    : $access->setOrganisation($organisation, $change, $actor->id);
            } catch (\InvalidArgumentException $refused) {
                $this->components->error($refused->getMessage());

                return self::FAILURE;
            }
        }

        $shown = $project instanceof Project
            ? $view->project($project, $organisation)
            : $view->organisation($organisation, (string) config('app.url'));

        if ($this->option('json') === true) {
            $this->line((string) json_encode($shown, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        foreach ($shown as $key => $value) {
            $this->line(sprintf('  %-22s %s', $key, is_array($value) ? (string) json_encode($value) : (is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value)));
        }

        return self::SUCCESS;
    }
}
