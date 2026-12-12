<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Access\PolicyRefused;
use App\Api\Presenter;
use App\Domains\DomainRefused;
use App\Domains\Domains;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Project;
use App\Support\Refusal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Putting a project on a hostname (§8.10.1, §8.19.1).
 *
 * 🛑 **This is the endpoint §8.20.2's amendment was waiting for.** Phase 32
 * recorded: *"The 422 itself is owed to Phase 33, which must return it from the
 * domain-mount endpoint for a `version_scope` naming a preview version … the
 * risk is that Phase 33 builds the endpoint without the check."* The check is
 * not here — it is in {@see Domains::mount()}, which refuses with
 * `domain.preview_version_not_mountable`, rendered as 422 by the central
 * {@see Refusal} handler. 🛑 **Deliberately not in the
 * controller**: a validation rule here would guard this door and leave the
 * dashboard's, the importer's and the CLI's open, which is the exact failure
 * shape this phase has now found four times — a control correct everywhere it
 * is called and not called everywhere.
 *
 * 🛑 `mode` is **not** accepted. §8.10.2 derives it: the first mount a project
 * gets is `canonical` and every later one is `serve`, and `is_indexable` is
 * derived from that in turn. A caller who could pass `canonical` could make a
 * project's second hostname the indexable one while the first kept serving —
 * two canonical answers for one project, which is what §8.10.3's unique index
 * exists to make impossible.
 */
final class DomainMountController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Domains  $domains  hostnames: claim, prove, serve and release */
    public function __construct(private readonly Domains $domains) {}

    /** The projects this hostname serves, in position order. */
    public function index(Request $request, string $domain): JsonResponse
    {
        $resolved = $this->locate(Domain::class, $domain);

        /** @var list<DomainMount> $mounts */
        $mounts = array_values(
            DomainMount::query()
                ->where('domain_id', $resolved->id)
                ->orderBy('position')
                ->orderBy('path_prefix')
                ->get()
                ->all(),
        );

        return new JsonResponse([
            'data' => array_map(fn (DomainMount $m): array => Presenter::domainMount($m), $mounts),
        ]);
    }

    /**
     * Mount a project on the hostname.
     *
     * @throws DomainRefused 422, through the central renderer —
     *                       including §8.20.2's preview scope and an
     *                       exposure outside §10.5's vocabulary
     * @throws PolicyRefused 422 `policy.exposure_widens`, for an exposure
     *                       that would widen the project's (§8.12.8)
     */
    public function store(Request $request, string $domain): JsonResponse
    {
        $resolvedDomain = $this->locate(Domain::class, $domain);

        $validated = $request->validate([
            'project' => ['required', 'string'],
            'path_prefix' => ['sometimes', 'string', 'max:255'],
            /*
             * 🛑 Shape only (C-03). The vocabulary and the narrowing rule are
             * {@see Domains::mount()}'s, which refuses an unknown value as
             * `domain.exposure_unknown` and a widening one as
             * `policy.exposure_widens`, so every caller that mounts a project
             * meets the same two refusals. The list this rule used to carry
             * was the endpoint's own and was wrong: it accepted `private`,
             * which the column cannot store, and refused `authenticated` and
             * `restricted`, which §10.5 names.
             *
             * 🛑 The field keeps the name `exposure`. It is REST API v3, one
             * of §8.1.11's versioned public contracts, in the request and in
             * the `domainMount` body alike, and renaming it to the column's
             * `mount_exposure` would break every client that sends it.
             */
            'exposure' => ['sometimes', 'string', 'max:32'],
            'version_scope' => ['sometimes', 'nullable', 'array'],
            'version_scope.*' => ['string', 'max:64'],
            // §10.5's `mode='redirect'`: a 301 to the canonical mount (B-81).
            'redirect' => ['sometimes', 'boolean'],
        ]);

        $project = $this->locate(Project::class, (string) $validated['project']);

        /** @var list<string>|null $scope */
        $scope = isset($validated['version_scope']) && is_array($validated['version_scope'])
            ? array_values(array_map('strval', $validated['version_scope']))
            : null;

        $mount = $this->domains->mount(
            domain: $resolvedDomain,
            project: $project,
            pathPrefix: (string) ($validated['path_prefix'] ?? ''),
            exposure: (string) ($validated['exposure'] ?? 'inherit'),
            versionScope: $scope,
            actorId: $this->actor($request),
            redirect: (bool) ($validated['redirect'] ?? false),
        );

        return new JsonResponse(['data' => Presenter::domainMount($mount)], 201);
    }

    /**
     * Detach a project from the hostname.
     *
     * Resolved within its domain: another hostname's mount is still inside this
     * tenant, so the identifier alone would otherwise be the authorisation.
     */
    public function destroy(Request $request, string $domain, string $mount): JsonResponse
    {
        $resolvedDomain = $this->locate(Domain::class, $domain);

        $resolvedMount = $this->locateWithin(
            DomainMount::class,
            $mount,
            'domain_id',
            $resolvedDomain->id,
        );

        $this->domains->unmount($resolvedMount, $this->actor($request));

        return new JsonResponse(null, 204);
    }
}
