<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\PasswordPolicy;
use App\Auth\Providers\Bindings;
use App\Http\Controllers\Projects\Concerns\AuthorisesAccessConfiguration;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Give a password binding a new shared password from the Access screen
 * (RM-370).
 *
 * 🛑 {@see Bindings::setSecrets()} stores only the hash, audits the change by
 * key and never by value, and ends every reader session the old password
 * opened: whoever a new password is meant to shut out is shut out now, not
 * when their session runs out.
 */
final class AccessBindingPasswordController
{
    use AuthorisesAccessConfiguration;

    /**
     * Change a password binding's shared password.
     *
     * @throws NotFoundHttpException when the binding is not this project's, or not a password binding
     * @throws ValidationException when the password breaks the policy or its confirmation differs
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, string $binding, Bindings $bindings): RedirectResponse
    {
        $actor = $this->authoriseAccess($request, $project);
        $row = $bindings->rowForProject($project, $binding) ?? abort(404);

        if ($row->type !== 'password') {
            abort(404);
        }

        // The dashboard's own policy, as on the create form: length and the four character types only.
        $password = (string) $request->validate(['password' => PasswordPolicy::rules()])['password'];

        $bindings->setSecrets((string) $row->id, ['password' => $password], $actor->id);

        return back()->with('status', 'binding-password-changed');
    }
}
