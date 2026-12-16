<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Organisations\Concerns\AuthorisesRepositories;
use App\Models\RepositoryCredential;
use App\Source\AccountInUse;
use App\Source\Provider;
use App\Source\SourceAccounts;
use App\Source\SourceRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Connect and remove the accounts private repositories are read with (§8.3.3). */
final class SourceAccountController
{
    use AuthorisesRepositories;

    /** @param  SourceAccounts  $accounts  connects and removes accounts */
    public function __construct(private readonly SourceAccounts $accounts) {}

    /** Connect an account. Its token is sealed and never shown again. */
    public function store(Request $request, string $organisationSlug): RedirectResponse
    {
        [$actor, $organisation] = $this->authoriseRepositories($request);
        $validated = $request->validate(SourceAccounts::rules());

        try {
            $this->accounts->connect(
                organisationId: $organisation->id,
                provider: Provider::from((string) $validated['provider']),
                host: isset($validated['host']) ? (string) $validated['host'] : null,
                name: (string) $validated['name'],
                token: (string) $validated['token'],
                username: isset($validated['username']) ? (string) $validated['username'] : null,
                actorId: $actor->id,
            );
        } catch (SourceRefused $refused) {
            return back()->withErrors(['host' => __('dashboard.repositories.address_refused', ['code' => $refused->identifier()])]);
        }

        return back()->with('status', 'connection_added');
    }

    /** Remove an account and its token, unless a repository still uses it. */
    public function destroy(Request $request, string $organisationSlug, RepositoryCredential $account): RedirectResponse
    {
        [$actor] = $this->authoriseRepositories($request);

        try {
            $this->accounts->remove($account, $actor->id);
        } catch (AccountInUse $inUse) {
            return back()->withErrors(['account' => $inUse->userMessage()]);
        }

        return back()->with('status', 'connection_removed');
    }
}
