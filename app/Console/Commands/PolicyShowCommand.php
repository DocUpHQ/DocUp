<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Access\ReaderPolicies;
use App\Api\Presenter;
use App\Auth\OrganisationContext;
use App\Console\Concerns\KeepsJsonOutputClean;
use App\Console\Concerns\ResolvesCliSubjects;
use Illuminate\Console\Command;

/**
 * `docup:policy:show` — a project's reader policy and its rules, in
 * evaluation order (RM-22).
 */
final class PolicyShowCommand extends Command
{
    use KeepsJsonOutputClean, ResolvesCliSubjects;

    protected $signature = 'docup:policy:show
        {project : The project, as its UUID, organisation/project or slug}
        {--json : Machine-readable output}';

    protected $description = 'Show a project\'s reader policy and rules';

    /** Show a project's reader policy and rules (§8.12.9). */
    public function handle(ReaderPolicies $policies, OrganisationContext $context): int
    {
        $project = $this->resolveProject($context, (string) $this->argument('project'));

        if ($project === null) {
            return self::FAILURE;
        }

        $policy = $policies->policyRow($project);

        if ($policy === null) {
            // Under --json, an object that says so, not a sentence (RM-802, B26-13).
            if ($this->option('json')) {
                $this->emitJson(['policy' => null, 'rules' => []]);

                return self::SUCCESS;
            }

            $this->warnAside($project->slug.' has no reader policy, so its visibility alone decides access');

            return self::SUCCESS;
        }

        $rules = array_map(
            static fn (\stdClass $rule): array => Presenter::readerPolicyRule($rule),
            $policies->ruleRows($project),
        );

        if ($this->option('json')) {
            $this->emitJson([
                'policy' => Presenter::readerPolicy($policy, $policies->generationOf($project)),
                'rules' => $rules,
            ]);

            return self::SUCCESS;
        }

        if ($rules === []) {
            $this->warnAside('the policy has NO RULES, so every reader is refused');

            return self::SUCCESS;
        }

        $this->table(
            ['#', 'id', 'label', 'effect', 'requirement', 'shadow'],
            array_map(static fn (array $rule): array => [
                (string) $rule['position'],
                (string) $rule['id'],
                (string) $rule['label'],
                (string) $rule['effect'],
                (string) json_encode($rule['requirement'], JSON_UNESCAPED_SLASHES),
                $rule['shadow'] === true ? 'yes' : '',
            ], $rules),
        );

        return self::SUCCESS;
    }
}
