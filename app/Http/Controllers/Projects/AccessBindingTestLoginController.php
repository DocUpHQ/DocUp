<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\CredentialTestLogin;
use App\Auth\Providers\Oidc\OidcRefused;
use App\Auth\Providers\Oidc\OidcTestLogin;
use App\Http\Controllers\Projects\Concerns\AuthorisesAccessConfiguration;
use App\Http\Controllers\Readers\OidcCallbackController;
use App\Models\Project;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.12.19's human test login, from the Access screen (RM-2 C-01).
 *
 * The operator presses the button and is sent to the provider; they sign in
 * there and the shared callback ({@see OidcCallbackController})
 * records them as the verifier and brings them back with the outcome. Then —
 * and only then — the binding can be made active.
 *
 * A POST, because it writes the single-use state the callback will consume;
 * an `Inertia::location()` answer, because the provider is another origin and
 * an Inertia visit cannot follow a plain redirect there.
 *
 * A share-link, reader-token or password binding has no provider: the form
 * sends a credential issued on it, which {@see CredentialTestLogin} checks
 * with the driver's own code, and the test login completes on the spot.
 */
final class AccessBindingTestLoginController
{
    use AuthorisesAccessConfiguration;

    /**
     * Start a test login from the Access screen, sending the operator to the provider (§8.12.19).
     */
    public function __invoke(
        Request $request,
        string $organisationSlug,
        Project $project,
        string $binding,
        Bindings $bindings,
        OidcTestLogin $testLogins,
        CredentialTestLogin $credentialTests,
    ): Response {
        $actor = $this->authoriseAccess($request, $project);
        $row = $bindings->rowForProject($project, $binding) ?? abort(404);

        if ($row->type !== 'oidc') {
            $validated = $request->validate([
                'credential' => ['nullable', 'string', 'max:512'],
                'password' => ['nullable', 'string', 'max:1024'],
            ]);

            try {
                $credentialTests->attempt(
                    bindingId: (string) $row->id,
                    operator: $actor,
                    credential: is_string($validated['credential'] ?? null) ? $validated['credential'] : null,
                    password: is_string($validated['password'] ?? null) ? $validated['password'] : null,
                    address: $request->ip(),
                );
            } catch (BindingRefused $refused) {
                return back()->withErrors(['binding' => $refused->identifier().': '.$refused->getMessage()]);
            }

            return back()->with('status', 'binding-test-login-passed');
        }

        try {
            $started = $testLogins->begin(
                bindingId: (string) $row->id,
                operator: $actor,
                returnPath: route('organisations.projects.access', ['organisation' => $organisationSlug, 'project' => $project->slug], absolute: false),
            );
        } catch (BindingRefused|OidcRefused $refused) {
            return back()->withErrors(['binding' => ($refused instanceof OidcRefused ? $refused->rejection->value : $refused->identifier()).': '.$refused->getMessage()]);
        }

        return Inertia::location($started['url']);
    }
}
