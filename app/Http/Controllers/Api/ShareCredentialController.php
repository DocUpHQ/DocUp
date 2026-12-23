<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\ReaderCredentials;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.19.1's "share credentials": §8.12.14's share links and §8.12.15's reader
 * tokens for one project (RM-2, RM-26).
 *
 * 🛑 **The secret is answered once**, in the 201, beside the credential, and
 * never again: only its hash is stored (§9.1.4), so a lost link is revoked
 * and issued afresh, not recovered. The listing carries the label, scope,
 * expiry and use count an operator needs to decide what to revoke.
 */
final class ShareCredentialController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  ReaderCredentials  $credentials  share links and reader tokens (§8.12.16) */
    public function __construct(private readonly ReaderCredentials $credentials) {}

    /** A project's share links and reader tokens, without their secrets (§8.12.14, §8.12.15). */
    public function index(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        return new JsonResponse([
            'data' => array_map(
                static fn (\stdClass $row): array => Presenter::shareCredential($row),
                $this->credentials->rowsForProject($resolved),
            ),
        ]);
    }

    /**
     * Issue one credential against one of the project's bindings.
     *
     * @throws BindingRefused 422 `credential.*` or
     *                        `binding.*`: a share link with no expiry, a
     *                        password on a reader token, a binding not
     *                        marked shareable, sharing disabled by
     *                        single-origin mode, or a binding the project
     *                        cannot reach
     */
    public function store(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $validated = $request->validate([
            'binding_id' => ['required', 'uuid'],
            'kind' => ['required', 'string', 'in:shared_link,reader_token'],
            'label' => ['required', 'string', 'max:120'],
            'versions' => ['sometimes', 'array'],
            'versions.*' => ['string', 'max:190'],
            'paths' => ['sometimes', 'array'],
            'paths.*' => ['string', 'max:512'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            'max_uses' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'password' => ['sometimes', 'nullable', 'string', 'min:8', 'max:200'],
            // §8.24.8: an explicit choice, never a default.
            'for_agents' => ['sometimes', 'boolean'],
        ]);

        /** @var list<string> $versions */
        $versions = array_values($validated['versions'] ?? []);
        /** @var list<string> $paths */
        $paths = array_values($validated['paths'] ?? []);
        $expiresAt = isset($validated['expires_at']) ? strtotime((string) $validated['expires_at']) : null;

        $issued = $this->credentials->issue(
            project: $resolved,
            bindingId: Uuid::toBytes((string) $validated['binding_id']),
            kind: $validated['kind'] === 'shared_link' ? 'shared_link' : 'reader_token',
            label: (string) $validated['label'],
            versionSlugs: $versions,
            pathPrefixes: $paths,
            expiresAt: $expiresAt === false ? null : $expiresAt,
            maxUses: isset($validated['max_uses']) ? (int) $validated['max_uses'] : null,
            password: isset($validated['password']) ? (string) $validated['password'] : null,
            actorId: $this->actor($request),
            forAgents: ($validated['for_agents'] ?? false) === true,
        );

        $row = $this->credentials->rowForProject($resolved, $issued['id']) ?? throw $this->notFound();

        return new JsonResponse([
            'data' => Presenter::shareCredential($row),
            'secret' => $issued['secret'],
        ], 201);
    }

    /** Revoke it. The row stays, revoked, for the audit trail and the listing. */
    public function destroy(Request $request, string $project, string $credential): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        $row = $this->credentials->rowForProject($resolved, $credential) ?? throw $this->notFound();

        $this->credentials->revoke((string) $row->id, 'operator', $this->actor($request));

        return new JsonResponse(null, 204);
    }
}
