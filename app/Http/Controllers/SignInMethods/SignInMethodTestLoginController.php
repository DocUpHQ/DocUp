<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\SignInMethods;

use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\Oidc\OidcRefused;
use App\Auth\Providers\Saml\SamlRefused;
use App\Auth\Providers\TestLogins\TestLogins;
use App\Http\Controllers\SignInMethods\Concerns\ResolvesSignInScope;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.12.19's test login of an installation-wide or organisation-wide method (RM-411).
 */
final class SignInMethodTestLoginController
{
    use ResolvesSignInScope;

    /** @param  Bindings  $bindings  the one writer of sign-in methods */
    public function __construct(private readonly Bindings $bindings) {}

    /** §8.12.19's test login, by the operator, before a method goes live. */
    public function __invoke(Request $request, TestLogins $testLogins): Response
    {
        [, $organisation, $actor] = $this->scope($request, write: true);
        $row = $this->row($request);

        $validated = $request->validate([
            'credential' => ['nullable', 'string', 'max:512'],
            'password' => ['nullable', 'string', 'max:1024'],
        ]);

        try {
            $started = $testLogins->run(
                bindingId: (string) $row->id,
                operator: $actor,
                presented: [
                    'credential' => is_string($validated['credential'] ?? null) ? $validated['credential'] : null,
                    'password' => is_string($validated['password'] ?? null) ? $validated['password'] : null,
                    'address' => $request->ip(),
                ],
                returnPath: $this->base($organisation),
            );
        } catch (BindingRefused|OidcRefused|SamlRefused $refused) {
            return back()->withErrors(['binding' => $refused->identifier().': '.$refused->getMessage()]);
        }

        return $started === null ? back()->with('status', 'binding-test-login-passed') : Inertia::location($started['url']);
    }
}
