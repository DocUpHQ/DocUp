<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Project;
use App\Models\User;
use App\Projects\AiCrawlerSettings;
use App\Seo\AiCrawlers;
use Illuminate\Console\Command;

/**
 * `docup:ai-crawlers` — §8.24.17's AI crawler policy from the host, beside the
 * dashboard's page and API v3's route, through the same service, so the same
 * rules and the same audit row.
 *
 * With no option it shows the three choices and what each comes to. With
 * `--training`, `--search` or `--user` it sets those, as the person `--as`
 * names.
 */
final class AiCrawlerPolicyCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:ai-crawlers
        {project : The project, as organisation/project or UUID}
        {--training= : AI training crawlers: inherit, allow or refuse}
        {--search= : AI search crawlers: inherit, allow or refuse}
        {--user= : Agents fetching for a person: inherit, allow or refuse}
        {--as= : The e-mail of the person making the change (required to change it)}
        {--json : Print the policy as JSON}';

    protected $description = 'Show or set which AI crawlers a project\'s robots.txt asks to stay away';

    /** Show the policy, or change the kinds named. */
    public function handle(AiCrawlerSettings $settings, OrganisationContext $context): int
    {
        $project = $this->resolveProject($context, (string) $this->argument('project'));

        if (! $project instanceof Project) {
            return self::FAILURE;
        }

        $context->for($project->organisation_id);

        $choices = [];

        foreach (array_keys(AiCrawlers::KINDS) as $kind) {
            $value = $this->option($kind);

            if (is_string($value) && $value !== '') {
                if (! in_array($value, AiCrawlers::CHOICES, true)) {
                    $this->components->error('--'.$kind.' is one of: '.implode(', ', AiCrawlers::CHOICES));

                    return self::FAILURE;
                }

                $choices[$kind] = $value;
            }
        }

        if ($choices !== []) {
            $email = $this->option('as');
            $actor = is_string($email) && $email !== '' ? $this->resolveUser($email) : null;

            if (! $actor instanceof User) {
                $this->components->error('name the person making the change with --as (an existing account)');

                return self::FAILURE;
            }

            $settings->set($project, $choices, $actor->id);
            $project->refresh();
        }

        $policy = $settings->describe($project);

        if ($this->option('json') === true) {
            $this->line((string) json_encode($policy, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(
            ['Kind', 'Choice', 'Comes to', 'Agents named'],
            array_map(static fn (array $row): array => [
                $row['kind'],
                $row['choice'],
                $row['effective'],
                implode(', ', $row['agents']),
            ], $policy['kinds']),
        );
        $this->line('These are requests a crawler may ignore; only access control stops one. List reviewed '.$policy['reviewed'].'.');

        return self::SUCCESS;
    }
}
