<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Api\Presenter;
use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:auth:create` — configure a project's authentication binding (§8.12.2;
 * Phase 42, RM-2, RM-22).
 *
 * The binding is created in `draft`, exactly as through the API. Moving it on
 * is `docup:auth:transition`, and `active` needs a passed probe and a human
 * test login (`docup:auth:test-login`) — this command cannot skip either.
 *
 * Configuration is `--config=key=value`, a value that parses as a JSON list,
 * object, boolean or integer taken as that (so
 * `--config='allowed_domains=["example.com"]'` is a list); secrets are named
 * with `--secret=client_secret` and their values read from standard input or
 * a hidden prompt, never from the command line.
 */
final class AuthCreateCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:auth:create
        {project : The project, as its UUID, organisation/project or slug}
        {type : The driver: oidc, saml, ldap, mtls, password, shared_link, reader_token, network}
        {name : A name operators will recognise}
        {--config=* : key=value configuration; a JSON value is decoded}
        {--secret=* : The name of a secret whose value is read from standard input}
        {--shareable : Let other projects in the organisation use it}
        {--as= : The e-mail of the operator to record as the actor}
        {--json : Machine-readable output}';

    protected $description = 'Create an authentication binding for a project, in draft (§8.12.2)';

    /** Create an authentication binding for a project, in draft (§8.12.2). */
    public function handle(Bindings $bindings, OrganisationContext $context): int
    {
        $project = $this->resolveProject($context, (string) $this->argument('project'));
        $actor = $this->actorId($this->option('as'));

        if ($project === null || $actor === false) {
            return self::FAILURE;
        }

        $config = [];

        foreach ($this->listOption('config') as $pair) {
            if (! str_contains($pair, '=')) {
                $this->components->error('--config takes key=value, not "'.$pair.'"');

                return self::INVALID;
            }

            [$key, $value] = explode('=', $pair, 2);
            $decoded = json_decode($value, true);
            $config[$key] = is_array($decoded) || is_bool($decoded) || is_int($decoded) ? $decoded : $value;
        }

        $secrets = [];

        foreach ($this->listOption('secret') as $name) {
            $secrets[$name] = $this->readSecret($name);
        }

        try {
            $id = $bindings->create(
                scopeType: 'project',
                scopeId: $project->id,
                type: (string) $this->argument('type'),
                name: (string) $this->argument('name'),
                config: $config,
                secrets: $secrets,
                organisationId: $project->organisation_id,
                shareable: (bool) $this->option('shareable'),
                actorId: $actor,
            );
        } catch (BindingRefused $refused) {
            $this->components->error($refused->identifier().': '.$refused->getMessage());

            return self::FAILURE;
        }

        $row = $bindings->rowForProject($project, Uuid::toText($id));

        if ($this->option('json') && $row !== null) {
            $this->emitJson(['data' => Presenter::binding($row)]);

            return self::SUCCESS;
        }

        $this->components->info('binding '.Uuid::toText($id).' created in draft');
        $this->line('  next: docup:auth:transition '.Uuid::toText($id).' verifying, then docup:auth:probe '.Uuid::toText($id));

        return self::SUCCESS;
    }
}
