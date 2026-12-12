<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Branding\CascadeLevel;
use App\Branding\ThemeRevisions;
use App\Branding\TokenRefused;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Models\ThemeRevision;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.19.1's "theme revisions" at project scope: list, draft, read and publish
 * (RM-26 O-05).
 *
 * 🛑 **Every rule lives in {@see ThemeRevisions}.** A draft is validated when
 * it is saved (§8.14.6) and publication is refused below 3:1 unless an
 * operator overrides with a reason (§8.14.5); both refusals reach the client
 * as §8.14.2's reason codes, 422. This controller adds only the scope: the
 * project in the path, and a revision of that project or "not found".
 *
 * Publication is {@see ThemeRevisionPublicationController}'s. Preview, asset
 * upload and organisation-level revisions are Phase 43's (D1-01, D1-03), with
 * the dashboard's theme screens.
 */
final class ThemeRevisionController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** A project's theme revisions (§8.14.6). */
    public function index(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        return new JsonResponse([
            'data' => array_map(
                static fn (ThemeRevision $revision): array => Presenter::themeRevision($revision),
                $this->revisions($resolved)->revisionsAt(CascadeLevel::Project, $resolved->id),
            ),
        ]);
    }

    /**
     * Save a draft. It affects no reader until it is published.
     *
     * @throws TokenRefused 422 with §8.14.2's reason code
     */
    public function store(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $validated = $request->validate([
            'tokens' => ['present', 'array'],
            'locks' => ['sometimes', 'array'],
            'chrome' => ['sometimes', 'array'],
            'email' => ['sometimes', 'array'],
        ]);

        /** @var array<array-key, mixed> $tokens */
        $tokens = $validated['tokens'];
        /** @var array<array-key, mixed> $locks */
        $locks = $validated['locks'] ?? [];
        /** @var array<array-key, mixed> $chrome */
        $chrome = $validated['chrome'] ?? [];
        /** @var array<array-key, mixed> $email */
        $email = $validated['email'] ?? [];

        $revision = $this->revisions($resolved)->draft(
            level: CascadeLevel::Project,
            scopeId: $resolved->id,
            organisationId: $resolved->organisation_id,
            tokens: $tokens,
            locks: $locks,
            chrome: $chrome,
            email: $email,
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::themeRevision($revision)], 201);
    }

    /** One of a project's theme revisions (§8.14.6). */
    public function show(Request $request, string $project, string $themeRevision): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        return new JsonResponse(['data' => Presenter::themeRevision($this->revision($resolved, $themeRevision))]);
    }

    private function revisions(Project $project): ThemeRevisions
    {
        return ThemeRevisions::make($project->organisation_id, $project->id);
    }

    private function revision(Project $project, string $reference): ThemeRevision
    {
        $id = Uuid::tryToBytes($reference);
        $revision = $id === null ? null : $this->revisions($project)->revisionAt(CascadeLevel::Project, $project->id, $id);

        if ($revision === null) {
            throw $this->notFound();
        }

        return $revision;
    }
}
