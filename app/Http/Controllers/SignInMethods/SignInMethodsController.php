<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\SignInMethods;

use App\Api\Presenter;
use App\Auth\PasswordPolicy;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Providers\DriverRegistry;
use App\Auth\Providers\Federation\GroupMappings;
use App\Auth\Providers\Federation\ProvisioningMode;
use App\Http\Controllers\SignInMethods\Concerns\ResolvesSignInScope;
use App\Models\Organisation;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * §8.12.3's installation-wide and organisation-wide sign-in methods, on the
 * dashboard (RM-411), with their group mappings (RM-817).
 *
 * Until now these were made from the command line (`docup:auth:create
 * --scope=…`) and, for an organisation, the API; a project's Access page
 * manages only that project's own. One controller serves both scopes, so the
 * two pages cannot drift apart: which scope a request is for is decided by
 * the route it came in on, never by anything it sends.
 *
 * 🛑 **Installation scope is an installation owner's with `installation.idp.manage`
 * (§8.13.2)**: LDAP, client certificates and header trust exist only there
 * (§8.12.17), and one such method serves every organisation. Organisation
 * scope is `organisation.update` in that organisation. Anyone else gets a 404,
 * and every write is in the step-up window the route asks for.
 *
 * Every change goes through {@see Bindings} and {@see GroupMappings}, the
 * same writers the command line and the API use, so the lifecycle, the probe,
 * the test login, the audit record and the epoch bump are theirs.
 */
final class SignInMethodsController
{
    use ResolvesSignInScope;

    /**
     * @param  Bindings  $bindings  the one writer of sign-in methods
     * @param  GroupMappings  $mappings  the one writer of their group mappings
     */
    public function __construct(
        private readonly Bindings $bindings,
        private readonly GroupMappings $mappings,
    ) {}

    /** The page: every method at this scope, with its group mappings. */
    public function show(Request $request): Response
    {
        [$scope, $organisation] = $this->scope($request);

        $rows = $scope === 'installation' ? $this->bindings->rowsForInstallation() : $this->bindings->rowsForOrganisation((string) $organisation?->id);

        return Inertia::render('SignInMethods/Index', [
            'scope' => $scope,
            'organisation' => $organisation === null ? null : ['slug' => (string) $organisation->slug, 'name' => (string) $organisation->name],
            'base' => $this->base($organisation),
            'bindings' => array_map(fn (\stdClass $row): array => [
                ...Presenter::binding($row),
                'mappings' => array_map(
                    static fn (array $mapping): array => Presenter::groupMapping((string) $row->id, $mapping),
                    $this->mappings->listFor((string) $row->id),
                ),
            ], $rows),
            'types' => self::typesAt($scope),
            // An installation-wide method's reader group names the organisation it is for (RM-817).
            'organisations' => $scope === 'installation'
                ? Organisation::query()->orderBy('name')->get(['id', 'name'])->map(static fn (Organisation $o): array => ['id' => Uuid::toText((string) $o->id), 'name' => (string) $o->name])->all()
                : [],
            'status' => $request->session()->get('status'),
            // The Access page's words for a method, and this page's own; statuses merged, not replaced.
            't' => array_replace_recursive((array) __('dashboard.access'), (array) __('dashboard.sign_in_methods')),
        ]);
    }

    /**
     * Create a method at this scope.
     *
     * @throws BindingRefused never: reported back to the form as an error
     */
    public function store(Request $request): RedirectResponse
    {
        [$scope, $organisation, $actor] = $this->scope($request, write: true);

        $validated = $request->validate([
            'type' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:120'],
            'issuer' => ['nullable', 'url:https', 'max:512'],
            'client_id' => ['nullable', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:1024'],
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

        // RM-370: a password method is useless without its password, so it is asked for here.
        if ($validated['type'] === 'password') {
            $secrets = ['password' => (string) $request->validate(['password' => PasswordPolicy::rules()])['password']];
        }

        try {
            $this->bindings->create(
                scopeType: $scope,
                scopeId: $organisation?->id,
                type: (string) $validated['type'],
                name: (string) $validated['name'],
                config: $config,
                secrets: $secrets,
                organisationId: $organisation?->id,
                shareable: (bool) ($validated['shareable'] ?? false),
                actorId: $actor->id,
            );
        } catch (BindingRefused $refused) {
            return back()->withErrors(['binding' => $refused->identifier().': '.$refused->getMessage()]);
        }

        return back()->with('status', 'binding-created');
    }

    /**
     * Move a method through §8.12.6's states.
     *
     * @param  string  ...$routeParameters  the route's own, arriving by position; read by name from the request
     */
    public function update(Request $request, string ...$routeParameters): RedirectResponse
    {
        [, , $actor] = $this->scope($request, write: true);
        $row = $this->row($request);

        $validated = $request->validate(['state' => ['required', 'string', Rule::enum(BindingState::class)]]);

        try {
            $this->bindings->transition((string) $row->id, BindingState::from((string) $validated['state']), $actor->id);
        } catch (BindingRefused $refused) {
            return back()->withErrors(['binding' => $refused->identifier().': '.$refused->getMessage()]);
        }

        return back()->with('status', 'binding-'.$validated['state']);
    }

    /**
     * Delete a method no credential, identity or rule still depends on.
     *
     * @param  string  ...$routeParameters  the route's own, arriving by position; read by name from the request
     */
    public function destroy(Request $request, string ...$routeParameters): RedirectResponse
    {
        [, , $actor] = $this->scope($request, write: true);
        $row = $this->row($request);

        try {
            $this->bindings->delete((string) $row->id, $actor->id);
        } catch (BindingRefused $refused) {
            return back()->withErrors(['binding' => $refused->identifier().': '.$refused->getMessage()]);
        }

        return back()->with('status', 'binding-deleted');
    }

    /**
     * The drivers a method may be created with here: permitted at the scope
     * (§8.12.4) and by the installation's `docup.auth.permitted_types`.
     *
     * @param  'installation'|'organisation'  $scope
     * @return list<string>
     */
    private static function typesAt(string $scope): array
    {
        $types = [];

        foreach (DriverRegistry::types() as $type) {
            try {
                DriverRegistry::permittedAt($type, $scope);
                $types[] = $type;
            } catch (BindingRefused) {
                continue;
            }
        }

        return $types;
    }
}
