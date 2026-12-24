<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Api\Presenter;
use App\Branding\Assets\AssetIntake;
use App\Branding\Assets\AssetKind;
use App\Branding\ThemeScope;
use App\Branding\TokenRefused;
use App\Branding\TokenRegistry;
use App\Models\ProjectVersion;
use App\Models\ThemeAsset;
use App\Models\ThemeRevision;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * 🛑 §8.14.6's draft, preview and publish, and §8.14.11's upload, for any
 * writable rung (RM-19 D1-01, RM-660).
 *
 * The project, organisation and installation theme screens are one screen
 * at three rungs, so they are one piece of code: a rule written here holds
 * on all three, and none can drift into accepting what another refuses. The
 * controllers that use it add only the rung and the gate. Every rule is in
 * the services {@see ThemeScope} reaches, which API v3 reaches too.
 */
trait ServesThemeScreen
{
    /** How many revisions the page lists, newest first, besides the live one. */
    public const int REVISIONS_SHOWN = 25;

    /**
     * The screen, with a preview when `?preview=<revision>` names one.
     *
     * @param  string  $component  the Inertia page
     * @param  array<string, mixed>  $props  the page's own props: its frame and subject
     * @param  \Closure(string): ?ProjectVersion|null  $versionNamed  a version of the
     *                                                                subject by slug, at
     *                                                                project scope only
     * @param  list<array{slug: string, language: string}>  $versions  what the preview may be shown on
     */
    private function themeScreen(
        Request $request,
        ThemeScope $scope,
        string $component,
        array $props,
        ?\Closure $versionNamed = null,
        array $versions = [],
    ): Response {
        /*
         * 🛑 The live revision and the newest few, with only what the table
         * shows. Every save makes a revision and none is removed, so sending
         * them all, tokens and chrome included, made the page slower with
         * every save (RM-806, B21-15).
         */
        $live = $scope->live();
        $listed = $scope->query()
            ->orderByDesc('revision_number')
            ->limit(self::REVISIONS_SHOWN)
            ->get(['id', 'revision_number', 'state', 'contrast_verdict', 'contrast_override', 'created_at'])
            ->all();

        if ($live instanceof ThemeRevision && ! in_array($live->revision_number, array_map(static fn (ThemeRevision $revision): int => $revision->revision_number, $listed), true)) {
            $listed[] = $live;
        }

        return Inertia::render($component, $props + [
            'revisions' => array_map(static fn (ThemeRevision $revision): array => [
                'id' => Uuid::toText($revision->id),
                'revision_number' => $revision->revision_number,
                'state' => $revision->state,
                'contrast_verdict' => $revision->contrast_verdict,
                'contrast_override' => $revision->contrast_override,
            ], $listed),
            'revisions_total' => $scope->query()->count(),
            // The editor starts from what is live, so a small change is a small edit.
            'live_tokens' => (object) ($live->tokens ?? []),
            /*
             * Only the tokens this rung may set (§8.14.1's per-token depth),
             * so the list never offers a token the grammar would refuse here.
             */
            'token_names' => array_keys(array_filter(
                TokenRegistry::all(),
                static fn ($token): bool => $token->settableAt($scope->level),
            )),
            'versions' => $versions,
            'asset_kinds' => array_map(static fn (AssetKind $kind): string => $kind->value, AssetKind::cases()),
            'assets' => array_map(static fn (ThemeAsset $asset): array => Presenter::themeAsset($asset), $scope->assets()),
            'preview' => $this->themePreview($request, $scope, $versionNamed),
            'status' => $request->session()->get('status'),
            // §9.5.2: the page's copy comes from the message file (RM-71).
            't' => __('dashboard.theme'),
        ]);
    }

    /**
     * Save a draft from the editor's JSON, then show its preview.
     *
     * @param  string  $screen  the screen's own URL, built from the route table
     */
    private function themeDraft(Request $request, ThemeScope $scope, User $actor, string $screen): RedirectResponse
    {
        $validated = $request->validate([
            'tokens' => ['required', 'string', 'max:65536'],
            'version' => ['nullable', 'string', 'max:255'],
        ]);

        $tokens = json_decode((string) $validated['tokens'], true);

        if (! is_array($tokens)) {
            return back()->withErrors(['tokens' => (string) __('dashboard.theme.not_json')])->withInput();
        }

        try {
            /*
             * 🛑 The page edits tokens, and everything else carries over from
             * the live revision (RM-661, §8.14.3). A draft from here held no
             * chrome, email slots or locks, so changing one colour and
             * publishing deleted what the API had published.
             */
            $revision = $scope->draft(tokens: $tokens, actorId: $actor->id);
        } catch (TokenRefused $refused) {
            // §8.14.2's reason code and the path, as the API answers them.
            return back()->withErrors(['tokens' => $refused->identifier().': '.$refused->userMessage()])->withInput();
        }

        return redirect()->to($screen.'?'.http_build_query(array_filter([
            'preview' => Uuid::toText($revision->id),
            'version' => $validated['version'] ?? null,
        ], static fn (mixed $value): bool => is_string($value) && $value !== '')));
    }

    /** §8.14.5 and §8.14.6: publish one of this rung's revisions, or say why not. */
    private function themePublish(Request $request, ThemeScope $scope, User $actor, string $reference): RedirectResponse
    {
        $found = $scope->find($reference);

        abort_if($found === null, 404);

        $validated = $request->validate([
            'override_contrast' => ['sometimes', 'boolean'],
            // §8.14.5: "an override with no reason is not an override".
            'reason' => ['required_if_accepted:override_contrast', 'nullable', 'string', 'max:500'],
        ]);

        try {
            $scope->revisions()->publish(
                revision: $found,
                actorId: $actor->id,
                override: (bool) ($validated['override_contrast'] ?? false),
                reason: (string) ($validated['reason'] ?? ''),
            );
        } catch (TokenRefused $refused) {
            return back()->withErrors(['publish' => $refused->identifier().': '.$refused->userMessage()]);
        }

        return back()->with('status', (string) __('dashboard.theme.published', ['number' => $found->revision_number]));
    }

    /**
     * 🛑 §8.14.11's intake: through {@see AssetIntake::accept()} and nothing
     * else, so an upload is sniffed, re-encoded or sanitised, and stored by
     * content hash. The file's own name is never read.
     */
    private function themeUpload(Request $request, ThemeScope $scope, User $actor): RedirectResponse
    {
        $validated = $request->validate([
            // The largest kind's cap, before the kind's own (RM-380).
            'file' => ['required', 'file', 'max:'.AssetIntake::largestCapKilobytes()],
            'kind' => ['required', 'string', Rule::enum(AssetKind::class)],
            'label' => ['required', 'string', 'min:1', 'max:120'],
        ]);

        $file = $validated['file'];
        $kind = AssetKind::from((string) $validated['kind']);

        try {
            // Measured before it is read: PHP takes a 1 GB body (RM-380).
            if ($file instanceof UploadedFile) {
                AssetIntake::assertWithinCap($kind, (int) $file->getSize());
            }

            $bytes = $file instanceof UploadedFile ? $file->get() : false;

            if (! is_string($bytes)) {
                return back()->withErrors(['file' => (string) __('dashboard.theme.unreadable')]);
            }

            $accepted = $scope->upload($bytes, $kind, (string) $validated['label'], $actor->id);
        } catch (TokenRefused $refused) {
            return back()->withErrors(['file' => $refused->identifier().': '.$refused->userMessage()]);
        }

        /*
         * 🛑 The value a token takes is the asset's id, and `asset:<id>` in a
         * font stack (RM-659, §8.14.7). The page said to use the content hash,
         * which the grammar refuses, and showed the id nowhere.
         */
        $id = Uuid::toText($accepted->asset->id);

        return back()->with('status', (string) __('dashboard.theme.uploaded', [
            'value' => $kind === AssetKind::Font ? 'asset:'.$id : $id,
        ]));
    }

    /**
     * The preview a `?preview=` names, on the `?version=` named, or null.
     *
     * @param  \Closure(string): ?ProjectVersion|null  $versionNamed
     * @return array<string, mixed>|null
     */
    private function themePreview(Request $request, ThemeScope $scope, ?\Closure $versionNamed): ?array
    {
        $reference = $request->query('preview');

        if (! is_string($reference) || $reference === '') {
            return null;
        }

        $revision = $scope->find($reference);

        abort_if($revision === null, 404);

        $slug = $request->query('version');
        $version = null;

        if ($versionNamed !== null && is_string($slug) && $slug !== '') {
            // A version of THIS project or nothing: the pair, never the slug alone.
            $version = $versionNamed($slug);

            abort_if($version === null, 404);
        }

        $delivered = $scope->delivery()->previewOf($scope->target($version?->id), $revision);

        return Presenter::themePreview($revision, $version, $delivered);
    }
}
