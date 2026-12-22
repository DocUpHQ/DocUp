<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\PasswordPolicy;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Providers\Federation\ProvisioningMode;
use App\Http\Controllers\Projects\Concerns\AuthorisesAccessConfiguration;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Create, move and delete a project's bindings from the Access screen (Phase
 * 42, RM-2 C-01). {@see Bindings} does the work and refuses what the API and
 * the CLI refuse; a refusal comes back as a form error carrying its reason
 * code, so the operator sees `binding.transition_not_permitted` and not a
 * generic failure.
 *
 * 🛑 `active` is reachable only after the probe and the human test login
 * ({@see AccessBindingTestLoginController}); the state machine refuses it
 * otherwise, and this controller has no way round it.
 */
final class AccessBindingController
{
    use AuthorisesAccessConfiguration;

    /** @param  Bindings  $bindings  the project's authentication bindings */
    public function __construct(private readonly Bindings $bindings) {}

    /** Add an authentication binding to the project from the Access screen (§8.12). */
    public function store(Request $request, string $organisationSlug, Project $project): RedirectResponse
    {
        $actor = $this->authoriseAccess($request, $project);

        $validated = $request->validate([
            'type' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:120'],
            'issuer' => ['nullable', 'url:https', 'max:512'],
            'client_id' => ['nullable', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:1024'],
            /*
             * RM-371: exactly the OIDC driver's three modes, so the value the
             * form sends is the value the driver accepts. The form used to
             * offer `existing_only`, which no driver knows, and could not
             * offer `create_reader_and_map_groups` at all.
             */
            'provisioning' => ['nullable', 'string', Rule::enum(ProvisioningMode::class)],
            'config' => ['nullable', 'json'],
            'shareable' => ['boolean'],
        ]);

        $config = is_string($validated['config'] ?? null) ? json_decode($validated['config'], true) : [];
        $config = is_array($config) ? $config : [];

        foreach (['issuer', 'client_id', 'provisioning'] as $key) {
            if (is_string($validated[$key] ?? null) && $validated[$key] !== '') {
                $config[$key] = $validated[$key];
            }
        }

        $secrets = is_string($validated['client_secret'] ?? null) && $validated['client_secret'] !== ''
            ? ['client_secret' => $validated['client_secret']]
            : [];

        /*
         * RM-370: a password binding with no password lets nobody in, and
         * the form used to make exactly that. The shared password follows
         * the dashboard's own policy, length and the four character types
         * only, and {@see Bindings::create()} keeps only its hash.
         */
        if ($validated['type'] === 'password') {
            $secrets = ['password' => (string) $request->validate(['password' => PasswordPolicy::rules()])['password']];
        }

        try {
            /** @var array<string, mixed> $config */
            $this->bindings->create(
                scopeType: 'project',
                scopeId: $project->id,
                type: (string) $validated['type'],
                name: (string) $validated['name'],
                config: $config,
                secrets: $secrets,
                organisationId: $project->organisation_id,
                shareable: (bool) ($validated['shareable'] ?? false),
                actorId: $actor->id,
            );
        } catch (BindingRefused $refused) {
            return back()->withErrors(['binding' => $refused->identifier().': '.$refused->getMessage()]);
        }

        return back()->with('status', 'binding-created');
    }

    /** Move the binding to another state (§8.12.6). */
    public function update(Request $request, string $organisationSlug, Project $project, string $binding): RedirectResponse
    {
        $actor = $this->authoriseAccess($request, $project);
        $row = $this->bindings->rowForProject($project, $binding) ?? abort(404);

        $validated = $request->validate([
            'state' => ['required', 'string', Rule::enum(BindingState::class)],
        ]);

        try {
            $this->bindings->transition((string) $row->id, BindingState::from((string) $validated['state']), $actor->id);
        } catch (BindingRefused $refused) {
            return back()->withErrors(['binding' => $refused->identifier().': '.$refused->getMessage()]);
        }

        return back()->with('status', 'binding-'.$validated['state']);
    }

    /** Delete one of the project's authentication bindings from the Access screen (§8.12). */
    public function destroy(Request $request, string $organisationSlug, Project $project, string $binding): RedirectResponse
    {
        $actor = $this->authoriseAccess($request, $project);
        $row = $this->bindings->rowForProject($project, $binding) ?? abort(404);

        try {
            $this->bindings->delete((string) $row->id, $actor->id);
        } catch (BindingRefused $refused) {
            return back()->withErrors(['binding' => $refused->identifier().': '.$refused->getMessage()]);
        }

        return back()->with('status', 'binding-deleted');
    }
}
