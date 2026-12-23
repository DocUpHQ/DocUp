<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

use App\Models\ApiReference;
use App\Models\Build;
use App\Models\ProjectVersionManifest;
use App\Support\Uuid;

/**
 * What a pointer flip did (§8.8.4).
 *
 * 🛑 `published: false` is a **success**, not an error. §8.8.4's zero-affected-
 * rows outcome means another build won the race, and this build's artifacts are
 * stored, valid and immediately selectable. The flag exists so a caller cannot
 * read the outcome as a failure by accident: an API returning 500 for a lost
 * race would have a CI pipeline retrying a build that worked.
 */
final class PublishOutcome
{
    /**
     * @param  bool  $published  whether this flip won the compare-and-swap
     * @param  Build|null  $build  null when a rollback target's build row has gone
     * @param  ProjectVersionManifest|null  $manifest  null in two cases, and both
     *                                                 mean no revision was minted: §8.8.7's approval gate
     *                                                 refused to publish a `manual` version whose
     *                                                 composition had drifted, or §8.8.5's pin
     *                                                 refused an automatic publish. Nothing was
     *                                                 written and nothing changed, which is exactly what
     *                                                 "no manifest" should mean.
     * @param  string|null  $previousManifestId  raw 16 bytes; what was being served
     * @param  bool  $awaitingApproval  §8.8.7: the composition changed and a
     *                                  human has to say yes. Distinct from losing the
     *                                  §8.8.4 race, which also reports `published: false`
     *                                  — the remedies differ and a caller must be able to
     *                                  tell "somebody else won" from "you need an approval".
     * @param  bool  $awaitingComponent  a required component of the site has no build yet, so
     *                                   nothing was published; its own build publishes both (RM-455)
     * @param  bool  $notSelected  no mount of the version selects this build: each is pinned
     *                             or tracks something this build is not (RM-546)
     */
    public function __construct(
        public readonly bool $published,
        public readonly ?Build $build,
        public readonly ?ProjectVersionManifest $manifest,
        public readonly ?string $previousManifestId,
        public readonly bool $awaitingApproval = false,
        public readonly bool $awaitingComponent = false,
        public readonly bool $notSelected = false,
    ) {}

    /**
     * Why the pointer did not move, or null when it did.
     *
     * RM-228: three different things report `published: false`, with three
     * different remedies, and a caller that reads only the flag tells an
     * operator the wrong one.
     *
     * - `awaiting_approval`: §8.8.7's gate. A human has to approve the
     *   changed composition.
     * - `awaiting_component`: another component the site needs is not built
     *   yet. Its build publishes this one with it.
     * - `pinned`: §8.8.5's pin refused an automatic publish. Someone has to
     *   unpin the version, or publish deliberately.
     * - `lost_race`: §8.8.4's compare-and-swap. Another build won, and
     *   nothing needs doing.
     * - `not_selected`: no mount of the version selects this build (RM-546),
     *   because each is pinned or tracks a branch or a build this is not.
     *   Change the mount's selector to publish it.
     *
     * Told apart by what was minted: the gate and the pin mint no manifest,
     * and a lost race minted one that the swap then did not install.
     *
     * @return 'awaiting_approval'|'awaiting_component'|'not_selected'|'pinned'|'lost_race'|null
     */
    public function refusal(): ?string
    {
        // Early returns rather than `match (true)`: the diff-scoped mutation
        // gate cannot attribute coverage to a multi-line match's first line.
        if ($this->published) {
            return null;
        }

        if ($this->awaitingApproval) {
            return 'awaiting_approval';
        }

        if ($this->awaitingComponent) {
            return 'awaiting_component';
        }

        if ($this->notSelected) {
            return 'not_selected';
        }

        if (! $this->manifest instanceof ProjectVersionManifest) {
            return 'pinned';
        }

        return 'lost_race';
    }

    /**
     * What the publish did, in the words an operator reading the build log
     * needs: each refusal by its own reason and remedy (RM-228).
     */
    public function narration(): string
    {
        return match ($this->refusal()) {
            null => 'published — the version now serves this build',
            'awaiting_approval' => 'succeeded, but not published: the composition changed and needs approval (§8.8.7)',
            'awaiting_component' => 'succeeded, but not published yet: another component of this site has no build; it is published with that one',
            'not_selected' => 'succeeded, but not published: no mount of this version selects this build; change its selector to publish it',
            'pinned' => 'succeeded, but not published: the version is pinned (§8.8.5)',
            'lost_race' => 'succeeded, but another build won the pointer (§8.8.4)',
        };
    }

    /** §10.3's state for this outcome, which the build row already carries. */
    public function buildState(): string
    {
        return $this->published ? 'published' : 'success_unpublished';
    }

    /**
     * The API representation.
     *
     * Here rather than in a controller because three endpoints return it, and
     * three copies of a response shape is three places for one of them to drift
     * — §8.19.1 requires an OpenAPI document to validate against live
     * responses, and it cannot if the same outcome renders differently per
     * route.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $build = $this->build;

        return [
            // 🛑 The flag a caller branches on. False means §8.8.4's race was
            // lost, which is a success with a different outcome.
            'published' => $this->published,
            'build' => $build === null ? null : [
                'id' => Uuid::toText($build->id),
                'state' => $build->state,
                'file_count' => $build->file_count,
                'total_bytes' => $build->total_bytes,
            ],
            'manifest' => $this->manifest === null ? null : [
                'id' => Uuid::toText($this->manifest->id),
                'revision' => $this->manifest->revision,
            ],
            'awaiting_approval' => $this->awaitingApproval,
            // Why it was not published: `pinned`, `awaiting_approval`, `awaiting_component`, `not_selected` or `lost_race`.
            'refusal' => $this->refusal(),
            'previous_manifest' => $this->previousManifestId === null
                ? null
                : Uuid::toText($this->previousManifestId),
            // §8.23.2: the ingest report. An upload has no build log, so the
            // advisory findings reach its author here.
            'api_references' => $build === null ? [] : self::apiReferences($build),
        ];
    }

    /**
     * The build's API references, as the upload's caller sees them.
     *
     * @return list<array{name: string, openapi_version: string, title: string, operations: int, advisory_findings: list<string>}>
     */
    private static function apiReferences(Build $build): array
    {
        return array_values(ApiReference::query()
            ->where('build_id', $build->id)
            ->orderBy('name')
            ->get()
            ->map(static fn (ApiReference $reference): array => [
                'name' => $reference->name,
                'openapi_version' => $reference->openapi_version,
                'title' => $reference->title,
                'operations' => $reference->operation_count,
                'advisory_findings' => $reference->advisory_findings ?? [],
            ])
            ->all());
    }
}
