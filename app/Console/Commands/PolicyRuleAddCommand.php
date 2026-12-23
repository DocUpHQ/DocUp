<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Access\PolicyRefused;
use App\Access\ReaderPolicies;
use App\Api\Presenter;
use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:policy:rule-add` — add a rule to a project's reader policy
 * (§8.12.9; RM-22).
 *
 * 🛑 The rule is checked when it is written, by the same parser and
 * satisfiability check as the API and the dashboard: an unsatisfiable
 * requirement is refused with §8.12.7's reason code, and nothing is stored.
 * The requirement is JSON, as §8.12.7 writes it — `{"leaf":"public"}`,
 * `{"leaf":"binding","binding":"<uuid>"}`, `{"all":[…]}`.
 */
final class PolicyRuleAddCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:policy:rule-add
        {project : The project, as its UUID, organisation/project or slug}
        {label : What the rule is for}
        {--requirement= : The requirement, as JSON (required)}
        {--deny : A deny rule; the default is allow}
        {--only-version=* : Only these version slugs (--version is the console\'s own)}
        {--language=* : Only these languages}
        {--path=* : Only these path patterns}
        {--public-cache : Let this rule\'s responses be publicly cached (public rules only)}
        {--shadow : Evaluate and log, but do not enforce}
        {--position= : Where in the order; the default is last}
        {--grant-ttl= : Seconds a grant from this rule lasts}
        {--as= : The e-mail of the operator to record as the actor}
        {--json : Machine-readable output}';

    protected $description = 'Add a rule to a project\'s reader policy';

    /** Add a rule to a project's reader policy (§8.12.9). */
    public function handle(ReaderPolicies $policies, OrganisationContext $context): int
    {
        $project = $this->resolveProject($context, (string) $this->argument('project'));
        $actor = $this->actorId($this->option('as'));

        if ($project === null || $actor === false) {
            return self::FAILURE;
        }

        $requirement = json_decode((string) $this->option('requirement'), true);

        if (! is_array($requirement)) {
            $this->components->error('--requirement takes the requirement as a JSON object');

            return self::INVALID;
        }

        // RM-640: a value that is not a whole number is refused, never read as "not given".
        $position = $this->wholeNumberOption('position', minimum: 0);
        $ttl = $this->wholeNumberOption('grant-ttl');

        if ($position === false || $ttl === false) {
            return self::INVALID;
        }

        try {
            /** @var array<string, mixed> $requirement */
            $id = $policies->addRule(
                project: $project,
                label: (string) $this->argument('label'),
                allow: ! $this->option('deny'),
                requirement: $requirement,
                versionSlugs: $this->listOption('only-version'),
                languages: $this->listOption('language'),
                pathPatterns: $this->listOption('path'),
                publicCacheMode: (bool) $this->option('public-cache'),
                shadow: (bool) $this->option('shadow'),
                position: $position,
                grantTtlSeconds: $ttl,
                actorId: $actor,
            );
        } catch (PolicyRefused $refused) {
            $this->components->error($refused->identifier().': '.$refused->getMessage());

            return self::FAILURE;
        }

        $rule = $policies->ruleRow($id);

        if ($this->option('json') && $rule !== null) {
            $this->emitJson(['data' => Presenter::readerPolicyRule($rule)]);

            return self::SUCCESS;
        }

        $this->components->info('rule '.Uuid::toText($id).' added');

        return self::SUCCESS;
    }
}
