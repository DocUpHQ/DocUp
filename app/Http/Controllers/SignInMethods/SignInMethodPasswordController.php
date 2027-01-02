<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\SignInMethods;

use App\Auth\PasswordPolicy;
use App\Auth\Providers\Bindings;
use App\Http\Controllers\SignInMethods\Concerns\ResolvesSignInScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A password method's new shared password, at installation or organisation scope (RM-411).
 */
final class SignInMethodPasswordController
{
    use ResolvesSignInScope;

    /** @param  Bindings  $bindings  the one writer of sign-in methods */
    public function __construct(private readonly Bindings $bindings) {}

    /** A password method's new shared password; every session the old one opened ends. */
    public function __invoke(Request $request): RedirectResponse
    {
        [, , $actor] = $this->scope($request, write: true);
        $row = $this->row($request);

        abort_unless($row->type === 'password', 404);

        $password = (string) $request->validate(['password' => PasswordPolicy::rules()])['password'];
        $this->bindings->setSecrets((string) $row->id, ['password' => $password], $actor->id);

        return back()->with('status', 'binding-password-changed');
    }
}
