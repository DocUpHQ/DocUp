<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\SignInMethods;

use App\Auth\Providers\Bindings;
use App\Http\Controllers\SignInMethods\Concerns\ResolvesSignInScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * §8.12.19's probe of an installation-wide or organisation-wide method (RM-411).
 */
final class SignInMethodProbeController
{
    use ResolvesSignInScope;

    /** @param  Bindings  $bindings  the one writer of sign-in methods */
    public function __construct(private readonly Bindings $bindings) {}

    /** §8.12.19's probe. */
    public function __invoke(Request $request): RedirectResponse
    {
        $this->scope($request, write: true);
        $result = $this->bindings->probe((string) $this->row($request)->id);

        return back()->with('status', $result->passed ? 'binding-probe-passed' : 'binding-probe-failed');
    }
}
