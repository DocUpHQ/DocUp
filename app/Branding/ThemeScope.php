<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Branding;

use App\Branding\Assets\AcceptedAsset;
use App\Branding\Assets\AssetIntake;
use App\Branding\Assets\AssetKind;
use App\Models\Project;
use App\Models\ThemeAsset;
use App\Models\ThemeRevision;
use App\Support\Uuid;
use Illuminate\Database\Eloquent\Builder;

/**
 * 🛑 One rung of §8.14.1's cascade that an operator can write: the
 * installation, an organisation or a project (RM-660).
 *
 * Every theme surface goes through this object: the dashboard's three
 * screens and API v3's organisation and project routes. It names the rung
 * once, and the services behind it ({@see ThemeRevisions}, {@see AssetIntake},
 * {@see ThemeDelivery}) are reached from here with that rung and no other.
 * A controller that built its own `scope_id` filter would be one more place
 * where the tenancy boundary is written by hand, and `theme_revisions` carries
 * no tenant scope ({@see ThemeRevision}), so that filter is the whole
 * boundary.
 *
 * Mount and version rungs are not here. §8.14.1 amended (RM-660, §1.1): they
 * are read but have no writer in 1.0, because an assignment names one fixed
 * revision, and publishing a new one would not move the mounts that use it.
 */
final readonly class ThemeScope
{
    /**
     * @param  string|null  $scopeId  raw 16 bytes; null at installation scope
     * @param  string|null  $organisationId  raw 16 bytes; the organisation the rung belongs to
     * @param  string|null  $projectId  raw 16 bytes, at project scope only
     */
    private function __construct(
        public CascadeLevel $level,
        public ?string $scopeId,
        public ?string $organisationId,
        public ?string $projectId,
    ) {}

    /** §8.14.12: the rung a sign-in page shows, and every project's base. */
    public static function installation(): self
    {
        return new self(CascadeLevel::Installation, null, null, null);
    }

    /**
     * An organisation's rung: its colours, and the locks every project in it inherits.
     *
     * @param  string  $organisationId  raw 16 bytes
     */
    public static function organisation(string $organisationId): self
    {
        return new self(CascadeLevel::Organisation, $organisationId, $organisationId, null);
    }

    /** One project's rung. */
    public static function project(Project $project): self
    {
        return new self(
            CascadeLevel::Project,
            (string) $project->id,
            (string) $project->organisation_id,
            (string) $project->id,
        );
    }

    /**
     * The revision service, bound to the assets this rung may name.
     *
     * {@see ThemeAssets} widens upwards only: a project may name its own,
     * its organisation's and the installation's assets, an organisation its
     * own and the installation's, and the installation only its own.
     */
    public function revisions(): ThemeRevisions
    {
        return ThemeRevisions::make($this->organisationId, $this->projectId);
    }

    /** The delivery service for a preview, bound as {@see self::revisions()} is. */
    public function delivery(): ThemeDelivery
    {
        return ThemeDelivery::make(organisationId: $this->organisationId, projectId: $this->projectId);
    }

    /**
     * The cascade a preview of this rung resolves: this rung and everything
     * above it, plus one of the project's versions where one is named.
     *
     * @param  string|null  $versionId  raw 16 bytes, at project scope only
     */
    public function target(?string $versionId = null): ThemeTarget
    {
        return new ThemeTarget(
            organisationId: $this->organisationId,
            projectId: $this->projectId,
            versionId: $this->level === CascadeLevel::Project ? $versionId : null,
        );
    }

    /**
     * Every revision at this rung, oldest first.
     *
     * @return list<ThemeRevision>
     */
    public function all(): array
    {
        return $this->revisions()->revisionsAt($this->level, $this->scopeId);
    }

    /**
     * One revision, only if it belongs to this rung; null otherwise, so
     * another rung's identifier reads as "not found".
     *
     * @param  string  $reference  the revision's id as text
     */
    public function find(string $reference): ?ThemeRevision
    {
        $id = Uuid::tryToBytes($reference);

        return $id === null ? null : $this->revisions()->revisionAt($this->level, $this->scopeId, $id);
    }

    /** The published revision at this rung, or null. */
    public function live(): ?ThemeRevision
    {
        return $this->query()->where('state', 'published')->orderByDesc('revision_number')->first();
    }

    /**
     * The rung's revisions, newest first, as a query for a screen to page.
     *
     * @return Builder<ThemeRevision>
     */
    public function query(): Builder
    {
        return ThemeRevision::query()
            ->where('scope_type', $this->level->value)
            ->when(
                $this->scopeId === null,
                static fn ($query) => $query->whereNull('scope_id'),
                fn ($query) => $query->where('scope_id', $this->scopeId),
            );
    }

    /**
     * Save a draft of this rung's tokens. Locks, chrome and email slots carry
     * over from the live revision unless given (RM-661, §8.14.3), so a screen
     * that edits only tokens cannot delete what the API published.
     *
     * @param  array<array-key, mixed>  $tokens
     * @param  array<array-key, mixed>|null  $locks  null keeps the live revision's
     * @param  array<array-key, mixed>|null  $chrome  null keeps the live revision's
     * @param  array<array-key, mixed>|null  $email  null keeps the live revision's
     *
     * @throws TokenRefused
     */
    public function draft(
        array $tokens,
        ?string $actorId,
        ?array $locks = null,
        ?array $chrome = null,
        ?array $email = null,
    ): ThemeRevision {
        $live = ($locks === null || $chrome === null || $email === null) ? $this->live() : null;

        return $this->revisions()->draft(
            level: $this->level,
            scopeId: $this->scopeId,
            organisationId: $this->organisationId,
            tokens: $tokens,
            locks: $locks ?? ($live === null ? [] : $live->locks),
            chrome: $chrome ?? ($live === null ? [] : $live->chrome),
            email: $email ?? ($live === null ? [] : $live->email),
            actorId: $actorId,
        );
    }

    /**
     * This rung's own uploaded assets, newest first.
     *
     * @return list<ThemeAsset>
     */
    public function assets(): array
    {
        return array_values(ThemeAsset::query()
            ->where('scope_type', $this->level->value)
            ->when(
                $this->scopeId === null,
                static fn ($query) => $query->whereNull('scope_id'),
                fn ($query) => $query->where('scope_id', $this->scopeId),
            )
            ->orderByDesc('id')
            ->get()
            ->all());
    }

    /**
     * §8.14.11's intake, at this rung.
     *
     * @throws TokenRefused when the file is refused
     */
    public function upload(string $bytes, AssetKind $kind, string $label, ?string $actorId): AcceptedAsset
    {
        return AssetIntake::make()->accept(
            bytes: $bytes,
            kind: $kind,
            label: $label,
            scope: $this->level,
            scopeId: $this->scopeId,
            organisationId: $this->organisationId,
            actorId: $actorId,
        );
    }
}
