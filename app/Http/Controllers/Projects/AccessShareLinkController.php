<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\ReaderCredentials;
use App\Domains\DefaultSubdomain;
use App\Http\Controllers\Projects\Concerns\AuthorisesAccessConfiguration;
use App\Http\Middleware\ConvertShareLink;
use App\Models\Project;
use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Issue and revoke share links and reader tokens from the Access screen
 * (§8.12.16; O-01).
 *
 * 🛑 **The secret is shown once.** It is flashed to the session for the one
 * page view that follows the issue and is gone after it; only its hash is
 * stored. A link the operator did not copy is revoked and issued again.
 */
final class AccessShareLinkController
{
    use AuthorisesAccessConfiguration;

    /** @param  ReaderCredentials  $credentials  share links and reader tokens (§8.12.16) */
    public function __construct(private readonly ReaderCredentials $credentials) {}

    /** Issue a share link or a reader token; its secret is shown once (§8.12.16). */
    public function store(Request $request, string $organisationSlug, Project $project, DefaultSubdomain $subdomains): RedirectResponse
    {
        $actor = $this->authoriseAccess($request, $project);

        $validated = $request->validate([
            'binding_id' => ['required', 'uuid'],
            'kind' => ['required', 'string', 'in:shared_link,reader_token'],
            'label' => ['required', 'string', 'max:120'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'password' => ['nullable', 'string', 'max:255'],
            // §8.24.8: an explicit choice, never a default.
            'for_agents' => ['sometimes', 'boolean'],
        ]);

        try {
            $issued = $this->credentials->issue(
                project: $project,
                bindingId: Uuid::toBytes((string) $validated['binding_id']),
                kind: $validated['kind'] === 'reader_token' ? 'reader_token' : 'shared_link',
                label: (string) $validated['label'],
                expiresAt: is_string($validated['expires_at'] ?? null) ? CarbonImmutable::parse($validated['expires_at'], 'UTC')->getTimestamp() : null,
                maxUses: isset($validated['max_uses']) ? (int) $validated['max_uses'] : null,
                password: is_string($validated['password'] ?? null) && $validated['password'] !== '' ? $validated['password'] : null,
                actorId: $actor->id,
                forAgents: ($validated['for_agents'] ?? false) === true,
            );
        } catch (BindingRefused $refused) {
            return back()->withErrors(['share' => $refused->identifier().': '.$refused->getMessage()]);
        }

        $host = $subdomains->hostFor($project);

        return back()->with('access.issued_secret', [
            'secret' => $issued['secret'],
            'url' => $validated['kind'] === 'shared_link' && $host !== null
                ? 'https://'.$host.'/?'.ConvertShareLink::PARAMETER.'='.$issued['secret']
                : null,
        ]);
    }

    /** Revoke. No step-up: revoking narrows access, and a control harder to turn off than on is one nobody turns off. */
    public function destroy(Request $request, string $organisationSlug, Project $project, string $credential): RedirectResponse
    {
        $actor = $this->authoriseAccess($request, $project);
        $row = $this->credentials->rowForProject($project, $credential) ?? abort(404);

        $this->credentials->revoke((string) $row->id, 'operator', $actor->id);

        return back()->with('status', 'share-link-revoked');
    }
}
