<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Api\Presenter;
use App\Branding\Assets\AssetKind;
use App\Branding\CascadeLevel;
use App\Branding\ThemeDelivery;
use App\Branding\ThemeRevisions;
use App\Branding\ThemeTarget;
use App\Branding\TokenRefused;
use App\Branding\TokenRegistry;
use App\Http\Controllers\Projects\Concerns\ResolvesThemeSubjects;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\ThemeAsset;
use App\Models\ThemeRevision;
use App\Projects\ProjectNavigation;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * 🛑 The dashboard's theme screen (RM-19 D1-01): §8.14.6's draft,
 * preview and publish, and §8.14.11's upload, for one project.
 *
 * This screen and the API v3 routes beside it are the branding service
 * layer's callers, without which an operator could brand nothing without
 * writing code. Both reach the same services, so a rule cannot hold on one
 * surface and not the other:
 *
 * - a draft is validated when it is saved, by {@see ThemeRevisions::draft()};
 * - a preview is {@see ThemeDelivery::previewOf()} on the chosen version,
 *   exactly what the API's preview answers and what publication will deliver;
 * - publication is refused below 3:1 unless overridden with a reason, by
 *   {@see ThemeRevisions::publish()}, which audits the override;
 * - an upload goes through {@see AssetIntake::accept()} and nothing else.
 *
 * The capability is `project.update`, as on the API, and as on the analytics
 * screen a person without it gets a 404 rather than a 403, so the screen does
 * not confirm that the project exists.
 */
final class ThemeController
{
    use ResolvesThemeSubjects;

    /** How many revisions the page lists, newest first, besides the live one. */
    public const int REVISIONS_SHOWN = 25;

    /**
     * The screen, with a preview when `?preview=<revision>` names one.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     */
    public function show(Request $request, string $organisationSlug, Project $project): Response
    {
        $this->authorise($request, $project);

        $revisions = $this->revisionsFor($project);

        /*
         * 🛑 The live revision and the newest few, with only what the table
         * shows. Every save makes a revision and none is removed, so sending
         * them all, tokens and chrome included, made the page slower with
         * every save (RM-806, B21-15).
         */
        $atProject = static fn () => ThemeRevision::query()
            ->where('scope_type', CascadeLevel::Project->value)
            ->where('scope_id', $project->id);
        $live = $atProject()->where('state', 'published')->orderByDesc('revision_number')->first();
        $listed = $atProject()
            ->orderByDesc('revision_number')
            ->limit(self::REVISIONS_SHOWN)
            ->get(['id', 'revision_number', 'state', 'contrast_verdict', 'contrast_override', 'created_at'])
            ->all();

        if ($live instanceof ThemeRevision && ! in_array($live->revision_number, array_map(static fn (ThemeRevision $revision): int => $revision->revision_number, $listed), true)) {
            $listed[] = $live;
        }

        $versions = ProjectVersion::query()
            ->where('project_id', $project->id)
            ->orderBy('language')
            ->orderBy('slug')
            ->get(['id', 'slug', 'language']);

        return Inertia::render('Projects/Theme', [
            'nav' => ProjectNavigation::for($request->user(), $organisationSlug, $project, 'theme'),
            'project' => [
                'uuid' => $project->uuid,
                'slug' => $project->slug,
                'name' => $project->name,
            ],
            'revisions' => array_map(static fn (ThemeRevision $revision): array => [
                'id' => Uuid::toText($revision->id),
                'revision_number' => $revision->revision_number,
                'state' => $revision->state,
                'contrast_verdict' => $revision->contrast_verdict,
                'contrast_override' => $revision->contrast_override,
            ], $listed),
            'revisions_total' => $atProject()->count(),
            // The editor starts from what is live, so a small change is a small edit.
            'live_tokens' => (object) ($live->tokens ?? []),
            'token_names' => array_keys(TokenRegistry::all()),
            'versions' => $versions->map(static fn (ProjectVersion $version): array => [
                'slug' => $version->slug,
                'language' => $version->language,
            ])->all(),
            'asset_kinds' => array_map(static fn (AssetKind $kind): string => $kind->value, AssetKind::cases()),
            'assets' => ThemeAsset::query()
                ->where('scope_type', CascadeLevel::Project->value)
                ->where('scope_id', $project->id)
                ->orderByDesc('id')
                ->get()
                ->map(static fn (ThemeAsset $asset): array => Presenter::themeAsset($asset))
                ->all(),
            'preview' => $this->preview($request, $project, $revisions),
            'status' => $request->session()->get('status'),
            // §9.5.2: the page's copy comes from the message file (RM-71).
            't' => __('dashboard.theme'),
        ]);
    }

    /**
     * Save a draft from the editor's JSON, then show its preview.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     */
    public function store(Request $request, string $organisationSlug, Project $project): RedirectResponse
    {
        $actor = $this->authorise($request, $project);

        $validated = $request->validate([
            'tokens' => ['required', 'string', 'max:65536'],
            'version' => ['nullable', 'string', 'max:255'],
        ]);

        $tokens = json_decode((string) $validated['tokens'], true);

        if (! is_array($tokens)) {
            return back()->withErrors(['tokens' => (string) __('dashboard.theme.not_json')])->withInput();
        }

        $revisions = $this->revisionsFor($project);

        /*
         * 🛑 The page edits tokens, and everything else carries over from the
         * live revision (RM-661, §8.14.3). A draft from here held no chrome,
         * email slots or locks, so changing one colour and publishing deleted
         * the navigation, footer, 404 text, mail wording and locks that the
         * API had published.
         */
        $live = null;

        foreach ($revisions->revisionsAt(CascadeLevel::Project, $project->id) as $candidate) {
            if ($candidate->state === 'published') {
                $live = $candidate;
            }
        }

        try {
            $revision = $revisions->draft(
                level: CascadeLevel::Project,
                scopeId: $project->id,
                organisationId: $project->organisation_id,
                tokens: $tokens,
                locks: $live === null ? [] : $live->locks,
                chrome: $live === null ? [] : $live->chrome,
                email: $live === null ? [] : $live->email,
                actorId: $actor->id,
            );
        } catch (TokenRefused $refused) {
            // §8.14.2's reason code and the path, as the API answers them.
            return back()->withErrors(['tokens' => $refused->identifier().': '.$refused->userMessage()])->withInput();
        }

        // Back to the theme screen by its route, not by the request's own URL:
        // the target is then built from the route table, never from input.
        $screen = route('organisations.projects.theme', ['organisation' => $organisationSlug, 'project' => $project]);

        return redirect()->to($screen.'?'.http_build_query(array_filter([
            'preview' => Uuid::toText($revision->id),
            'version' => $validated['version'] ?? null,
        ], static fn (mixed $value): bool => is_string($value) && $value !== '')));
    }

    /**
     * The preview a `?preview=` names, on the `?version=` named, or null.
     *
     * @return array<string, mixed>|null
     */
    private function preview(Request $request, Project $project, ThemeRevisions $revisions): ?array
    {
        $reference = $request->query('preview');

        if (! is_string($reference) || $reference === '') {
            return null;
        }

        $revision = $this->revisionOf($revisions, $project, $reference);
        $slug = $request->query('version');
        $version = null;

        if (is_string($slug) && $slug !== '') {
            // A version of THIS project or nothing: the pair, never the slug alone.
            $version = ProjectVersion::query()
                ->where('project_id', $project->id)
                ->where('slug', $slug)
                ->orderBy('language')
                ->first();

            abort_if($version === null, 404);
        }

        $delivered = ThemeDelivery::make(
            organisationId: $project->organisation_id,
            projectId: $project->id,
        )->previewOf(new ThemeTarget(
            organisationId: $project->organisation_id,
            projectId: $project->id,
            mountId: null,
            versionId: $version?->id,
        ), $revision);

        return Presenter::themePreview($revision, $version, $delivered);
    }
}
