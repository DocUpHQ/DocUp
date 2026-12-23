<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Api\Presenter;
use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\DriverRegistry;
use App\Auth\Providers\Oidc\AuthorisationRequest;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:auth:create` — configure an authentication binding (§8.12.2;
 * RM-2, RM-22).
 *
 * 🛑 RM-372: at any of §8.12.3's three scopes. Every path that created a
 * binding said `project`, and {@see DriverRegistry::scopePermits()}
 * allows LDAP, mTLS and header trust at installation scope only, so none of
 * the three could be configured at all, nor could an organisation sign its
 * readers in to every project with one identity provider. `--scope` chooses:
 * `project` (the default; the first argument names the project),
 * `organisation` (it names the organisation) or `installation` (it is the word
 * `installation`, so that the widest scope is never chosen by accident).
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
        {project : The project, as its UUID, organisation/project or slug; with --scope=organisation the organisation; with --scope=installation the word installation}
        {type : The driver: oidc, saml, ldap, mtls, password, shared_link, reader_token, network}
        {name : A name operators will recognise}
        {--config=* : key=value configuration; a JSON value is decoded}
        {--secret=* : The name of a secret whose value is read from standard input}
        {--scope=project : Where the binding applies: project, organisation or installation}
        {--shareable : Let other projects in the organisation use it}
        {--as= : The e-mail of the operator to record as the actor}
        {--json : Machine-readable output}';

    protected $description = 'Create an authentication binding for a project, an organisation or the installation, in draft';

    /** Create an authentication binding for a project, in draft (§8.12.2). */
    public function handle(Bindings $bindings, OrganisationContext $context): int
    {
        $scope = $this->scope($context);
        $actor = $this->actorId($this->option('as'));

        if ($scope === null || $actor === false) {
            return $scope === null && ! in_array($this->option('scope'), ['project', 'organisation', 'installation'], true)
                ? self::INVALID
                : self::FAILURE;
        }

        [$scopeType, $scopeId, $organisationId, $project] = $scope;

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
            /*
             * Not inside an organisation context, as before RM-372: the writer
             * takes the organisation as an argument and reads nothing scoped.
             */
            $id = $bindings->create(
                scopeType: $scopeType,
                scopeId: $scopeId,
                type: (string) $this->argument('type'),
                name: (string) $this->argument('name'),
                config: $config,
                secrets: $secrets,
                organisationId: $organisationId,
                shareable: $scopeType === 'project' && (bool) $this->option('shareable'),
                actorId: $actor,
            );
        } catch (BindingRefused $refused) {
            $this->components->error($refused->identifier().': '.$refused->getMessage());

            return self::FAILURE;
        }

        $row = match ($scopeType) {
            'installation' => $bindings->rowForInstallation(Uuid::toText($id)),
            'organisation' => $bindings->rowForOrganisation((string) $scopeId, Uuid::toText($id)),
            default => $project === null ? null : $bindings->rowForProject($project, Uuid::toText($id)),
        };

        if ($this->option('json') && $row !== null) {
            $this->emitJson(['data' => Presenter::binding($row)]);

            return self::SUCCESS;
        }

        $this->components->info('binding '.Uuid::toText($id).' created in draft');
        if ($this->argument('type') === 'oidc') {
            $this->line('  register this redirect URI at the provider: '.AuthorisationRequest::ownCallback($id));
        }

        $this->line('  next: docup:auth:transition '.Uuid::toText($id).' verifying, then docup:auth:probe '.Uuid::toText($id));

        return self::SUCCESS;
    }

    /**
     * The scope the options name: its type, its id and its organisation, or
     * null after saying what is wrong.
     *
     * @return array{'installation'|'organisation'|'project', string|null, string|null, Project|null}|null ids raw 16 bytes; the project for project scope
     */
    private function scope(OrganisationContext $context): ?array
    {
        $subject = (string) $this->argument('project');

        switch ($this->option('scope')) {
            case 'project':
                $project = $this->resolveProject($context, $subject);

                return $project === null ? null : ['project', $project->id, $project->organisation_id, $project];

            case 'organisation':
                $organisation = $this->resolveOrganisation($context, $subject);

                return $organisation === null ? null : ['organisation', $organisation->id, $organisation->id, null];

            case 'installation':
                if ($subject !== 'installation') {
                    $this->components->error('with --scope=installation, write installation where the project goes');

                    return null;
                }

                return ['installation', null, null, null];

            default:
                $this->components->error('--scope takes project, organisation or installation');

                return null;
        }
    }
}
