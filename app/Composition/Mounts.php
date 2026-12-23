<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition;

use App\Access\ReaderPolicies;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\AccessLevel;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The write side of §8.7.2's composition edge.
 *
 * The write path for `component_mounts`, beside all three of §8.7.3's unique
 * constraints, so the two rules a unique index cannot
 * express — §8.7.7's ceiling and §8.7.8's grant — are asked before a row is
 * inserted rather than discovered afterwards.
 *
 * 🛑 **Refusals are thrown, and the index is still the arbiter.** Every
 * check here is also a `UNIQUE` constraint, and the constraint is what
 * actually holds: two concurrent mounts of one component both pass the
 * check and one loses on the insert. The checks exist to make the common
 * case report something a human can read; the index exists to make the
 * race impossible. Catching the violation and re-reporting it as the same
 * identifier is what keeps the two answers identical.
 */
final readonly class Mounts
{
    /**
     * @param  MountPolicy  $policy  §8.7.7's ceiling and §8.7.8's grant, asked before a mount
     *                               exists
     * @param  ReaderPolicies  $policies  each project's reader policy
     */
    public function __construct(
        private MountPolicy $policy = new MountPolicy,
        private ReaderPolicies $policies = new ReaderPolicies,
    ) {}

    /**
     * Mount a component on a project version.
     *
     * 🛑 **Every check and the write are one transaction (B-03).** §8.7.8's
     * grant and §8.7.7's ceiling are read inside the transaction that
     * inserts the row, with the component row locked first and re-read
     * under the lock — so a grant revoked, or a ceiling changed, cannot land
     * between the answer and the insert it permits. Asked outside the
     * transaction, each would be a check-then-act race against the write it
     * guards. The locked row is the one {@see Components::setMinAccess()}
     * writes, so a mount and a ceiling change on one component are serialised
     * on it rather than interleaved, and the snapshot written here is the
     * ceiling the other left behind.
     *
     * @param  string  $mountPath  '' for the primary mount at the version root
     * @param  SelectorKind  $selector  §8.7.5; the mount's version selector
     * @param  string|null  $selectorValue  the ref, pattern, range or build id
     * @param  MirrorFallback|null  $mirrorFallback  §8.7.5; required by `mirror_label`
     * @param  bool  $shadowingOverride  🛑 §8.7.15's explicit audited override
     * @param  list<string>  $confirmedPathRules  UUID text: §12.3's
     *                                            re-confirmation of the path
     *                                            rules the mount re-scopes
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws CompositionRefused
     * @throws ModelNotFoundException when the component was deleted while the
     *                                mount was being made, or belongs to
     *                                another organisation than the version
     */
    public function attach(
        ProjectVersion $version,
        Component $component,
        string $mountPath = '',
        bool $isPrimary = true,
        bool $isRequired = true,
        ?string $baseUrlMode = null,
        ?string $actorId = null,
        SelectorKind $selector = SelectorKind::LatestSuccess,
        ?string $selectorValue = null,
        ?MirrorFallback $mirrorFallback = null,
        bool $shadowingOverride = false,
        array $confirmedPathRules = [],
    ): ComponentMount {
        $this->assertCanonicalPath($mountPath);

        return DB::transaction(fn (): ComponentMount => $this->attachLocked(
            $version,
            $component,
            $mountPath,
            $isPrimary,
            $isRequired,
            $baseUrlMode,
            $actorId,
            $selector,
            $selectorValue,
            $mirrorFallback,
            $shadowingOverride,
            $confirmedPathRules,
        ));
    }

    /**
     * {@see self::attach()}'s body, inside its transaction.
     *
     * @param  list<string>  $confirmedPathRules  UUID text
     *
     * @throws CompositionRefused
     * @throws ModelNotFoundException
     */
    private function attachLocked(
        ProjectVersion $version,
        Component $given,
        string $mountPath,
        bool $isPrimary,
        bool $isRequired,
        ?string $baseUrlMode,
        ?string $actorId,
        SelectorKind $selector,
        ?string $selectorValue,
        ?MirrorFallback $mirrorFallback,
        bool $shadowingOverride,
        array $confirmedPathRules,
    ): ComponentMount {
        /*
         * 🛑 The version first, because its other mounts are what decide
         * §8.7.15's overlap. Only the component was locked, so two mounts
         * attached at once, `guide` and `guide/api`, each saw no other and
         * one hid part of the other with no override asked for (RM-794,
         * B12-23). Version, then component, the order everywhere.
         */
        ProjectVersion::query()->whereKey($version->id)->lockForUpdate()->first();

        /*
         * 🛑 The row as it is NOW, not as the caller loaded it. The owner
         * decides §8.7.8 and the ceiling decides §8.7.7 and the snapshot, so
         * deciding either from a model read before the lock would put the
         * race straight back.
         */
        $component = Component::query()
            ->whereKey($given->id)
            /*
             * 🛑 A mount never crosses organisations (§8.2.1). The tenancy
             * scope already hides another organisation's component from a
             * scoped caller; this is the second control, on the write path
             * itself, for a caller that spans every organisation, such as a
             * console command or a job (RM-233). Not found, as
             * the scope would answer, so the refusal reveals nothing about
             * another organisation.
             */
            ->where('organisation_id', $version->organisation_id)
            ->lockForUpdate()
            ->firstOrFail();

        $project = $version->project;

        $this->assertGranted($component, $actorId);
        $this->assertWithinCeiling($component, $version, $project);
        $this->assertRoomForAnotherMount($version, $component, $mountPath, $isPrimary, $shadowingOverride);
        $this->assertPathRulesConfirmed($version, $mountPath, 'mounting', $confirmedPathRules);

        $mount = new ComponentMount;

        try {
            $mount->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $version->organisation_id,
                'project_version_id' => $version->id,
                'component_id' => $component->id,
                'mount_path' => $mountPath,
                'base_url_mode' => $baseUrlMode,
                'selector_kind' => $selector->value,
                'selector_value' => $selectorValue,
                'mirror_fallback' => $mirrorFallback?->value,
                'is_required' => $isRequired,
                'is_primary' => $isPrimary,
                'shadowing_override' => $shadowingOverride,

                /*
                 * 🛑 §8.7.7's "denormalised into the published manifest".
                 * Snapshotted HERE, at mount time, from the component's
                 * ceiling as it is now — not read through the relation at
                 * publish time. §8.7.7 makes loosening a ceiling "a
                 * separate audited action that re-validates every existing
                 * mount", which only means anything if the mount records
                 * what it was validated against.
                 */
                'min_access_snapshot' => $component->min_access->value,
            ])->save();
        } catch (UniqueConstraintViolationException $collision) {
            // The index got there first. Re-reported as the refusal the
            // check above would have produced, so a caller sees one
            // identifier whichever way it was caught.
            throw CompositionRefused::of(
                $this->rejectionFor($collision->getMessage()),
                'refused by the database index',
            );
        }

        Audit::record(
            action: 'component.mounted',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $version->organisation_id,
            actorId: $actorId,
            subjectType: 'component_mount',
            subjectId: $mount->id,
            payload: [
                'component' => $component->key,
                'project_version' => Uuid::toText($version->id),
                'mount_path' => $mountPath,
                'min_access' => $component->min_access->value,
                'selector_kind' => $selector->value,
                // 🛑 §8.7.15's override is a weakening, so it is audited on
                // change even though §20.4's registry is for installation-level
                // flags and this one is per mount.
                'shadowing_override' => $shadowingOverride,
                // §12.3: who re-scoped which rules, on the record (C-19).
                ...($confirmedPathRules === [] ? [] : ['confirmed_path_rules' => $confirmedPathRules]),
            ],
        );

        return $mount;
    }

    /**
     * 🛑 §8.7.3's half that an index cannot express, checked at publish.
     *
     * > "the two halves the index cannot enforce — that **at least one**
     * > exists, and that it sits at `mount_path=''` — MUST be enforced at
     * > publish time, which fails closed when either does not hold."
     *
     * MySQL has no partial unique index, so the generated `primary_marker`
     * column enforces *at most one*. Nothing in the schema can require that
     * one exists, because a version with no mounts at all is a legitimate
     * intermediate state — it is only publishing it that is not.
     *
     * @throws CompositionRefused
     */
    public function assertPublishable(ProjectVersion $version): void
    {
        /** @var list<ComponentMount> $mounts */
        $mounts = array_values(
            ComponentMount::query()->where('project_version_id', $version->id)->get()->all(),
        );

        $primary = null;

        foreach ($mounts as $mount) {
            if ($mount->is_primary) {
                $primary = $mount;
            }
        }

        if (! $primary instanceof ComponentMount) {
            throw CompositionRefused::of(
                CompositionRejection::PrimaryMountMissing,
                'a version with no primary mount has no root index.html, no 404.html and no theme assets',
            );
        }

        if ($primary->mount_path !== '') {
            throw CompositionRefused::of(
                CompositionRejection::PrimaryMountNotAtRoot,
                'the primary mount is at "'.$primary->mount_path.'"',
            );
        }

        /*
         * 🛑 §8.7.7's ceiling again, at publish rather than at mount.
         *
         * A mount validated in March can be invalid in June: the project's
         * visibility may have been loosened, or the component's ceiling
         * tightened. §8.7.7 calls for re-validation on both of those paths,
         * and this is the backstop that makes a missed one fail closed
         * rather than publish a declassified version.
         */
        foreach ($mounts as $mount) {
            $component = $mount->component;

            if (! $component instanceof Component) {
                continue;
            }

            if (! $this->policy->permitsMount($component, $version)) {
                throw CompositionRefused::of(
                    CompositionRejection::CeilingExceeded,
                    $component->key.' requires '.$component->min_access->value
                        .' and this version is effectively '
                        .$this->policy->effectiveVisibility($version)->value,
                );
            }
        }
    }

    /** @throws CompositionRefused */
    private function assertGranted(Component $component, ?string $actorId): void
    {
        if (! $this->policy->permitsActor($component, $actorId)) {
            throw CompositionRefused::of(
                CompositionRejection::GrantMissing,
                'no component_grants row lets this actor mount '.$component->key,
            );
        }
    }

    /** @throws CompositionRefused */
    private function assertWithinCeiling(Component $component, ProjectVersion $version, ?Project $project): void
    {
        if ($this->policy->permitsMount($component, $version, $project)) {
            return;
        }

        throw CompositionRefused::of(
            CompositionRejection::CeilingExceeded,
            $component->key.' requires '.$component->min_access->value
                .' and this version is effectively '
                .$this->policy->effectiveVisibility($version, $project)->value,
        );
    }

    /**
     * @throws CompositionRefused
     */
    private function assertRoomForAnotherMount(
        ProjectVersion $version,
        Component $component,
        string $mountPath,
        bool $isPrimary,
        bool $shadowingOverride,
    ): void {
        /** @var list<ComponentMount> $existing */
        $existing = array_values(
            ComponentMount::query()->where('project_version_id', $version->id)->get()->all(),
        );

        foreach ($existing as $mount) {
            if ($mount->component_id === $component->id) {
                throw CompositionRefused::of(
                    CompositionRejection::ComponentAlreadyMounted,
                    $component->key.' is already mounted at "'.$mount->mount_path.'"',
                );
            }

            if ($mount->mount_path === $mountPath) {
                throw CompositionRefused::of(
                    CompositionRejection::MountPathTaken,
                    '"'.$mountPath.'" is taken',
                );
            }

            if ($isPrimary && $mount->is_primary) {
                throw CompositionRefused::of(
                    CompositionRejection::PrimaryMountExists,
                    'a version has exactly one primary mount (§8.7.3)',
                );
            }

            /*
             * 🛑 §8.7.15: "A new mount path that is a prefix of, or
             * prefixed by, an existing mount path in the same project
             * version MUST be **refused by default**; on explicit audited
             * override the system MUST auto-generate redirect rows for
             * every shadowed path identified from the affected builds'
             * file manifests."
             *
             * The override does NOT skip the work — it moves it to publish,
             * where {@see CompositionCollisions} can see the actual file
             * manifests and tell a shadowed path (which gets a redirect)
             * from a genuine collision (which §8.7.14 still refuses).
             */
            if (! $shadowingOverride && MountShadowing::conflict($mountPath, $mount->mount_path)) {
                throw CompositionRefused::of(
                    CompositionRejection::MountPathShadows,
                    '"'.$mountPath.'" and "'.$mount->mount_path.'" shadow one another',
                );
            }
        }
    }

    /**
     * A mount path is a path prefix, not a URL.
     *
     * No leading or trailing slash, no dot segments, no empty segments.
     * `''` is the root and is the only empty value accepted. The resolver
     * matches on segment boundaries (§7.3), so a path with a trailing slash
     * would be a prefix that never matches and a mount nothing ever reaches.
     *
     * @throws CompositionRefused
     */
    private function assertCanonicalPath(string $mountPath): void
    {
        if ($mountPath === '') {
            return;
        }

        if (preg_match('#^[a-z0-9][a-z0-9._-]*(/[a-z0-9][a-z0-9._-]*)*$#', $mountPath) !== 1) {
            throw CompositionRefused::of(
                CompositionRejection::MountPathNotCanonical,
                '"'.$mountPath.'" is not a canonical mount path',
            );
        }
    }

    /**
     * Which of §8.7.3's three indexes refused.
     *
     * Read from the constraint name, because MySQL's message names it and a
     * refusal that said only "the database said no" would leave an operator
     * guessing which of three rules they broke.
     */
    private function rejectionFor(string $message): CompositionRejection
    {
        if (str_contains($message, 'component_mounts_component_unique')) {
            return CompositionRejection::ComponentAlreadyMounted;
        }

        if (str_contains($message, 'component_mounts_primary_unique')) {
            return CompositionRejection::PrimaryMountExists;
        }

        return CompositionRejection::MountPathTaken;
    }

    /**
     * Detach a mount.
     *
     * 🛑 §8.7.20: "A published manifest and its builds MUST keep serving
     * unchanged when a component becomes orphaned, a repository is retired
     * or a mount is detached." So this removes the edge and touches no
     * manifest — the live version goes on serving the bytes it was
     * published with, and the detachment takes effect at the next publish,
     * which §8.7.20's second sentence makes fail closed if a required mount
     * cannot resolve.
     *
     * @param  string|null  $actorId  raw 16 bytes
     * @param  list<string>  $confirmedPathRules  UUID text: §12.3's
     *                                            re-confirmation of the path
     *                                            rules the detachment
     *                                            re-scopes
     *
     * @throws CompositionRefused
     */
    public function detach(ComponentMount $mount, ?string $actorId = null, array $confirmedPathRules = []): void
    {
        $organisationId = $mount->organisation_id;
        $mountId = $mount->id;
        $componentId = $mount->component_id;

        $version = $mount->projectVersion;

        // A mount on a deleted version re-scopes nothing: no rule reaches a
        // version nobody can be served.
        if ($version instanceof ProjectVersion) {
            $this->assertPathRulesConfirmed($version, $mount->mount_path, 'detaching', $confirmedPathRules);
        }

        DB::transaction(static function () use ($mount): void {
            $mount->delete();
        });

        Audit::record(
            action: 'component.unmounted',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $organisationId,
            actorId: $actorId,
            subjectType: 'component_mount',
            subjectId: $mountId,
            payload: [
                'component' => Uuid::toText($componentId),
                ...($confirmedPathRules === [] ? [] : ['confirmed_path_rules' => $confirmedPathRules]),
            ],
        );
    }

    /**
     * 🛑 §12.3: a mount change must re-confirm the path rules it re-scopes
     * (C-19).
     *
     * > "Changing a mount prefix therefore invalidates dependent path rules
     * > and MUST require re-confirmation — otherwise a prefix edit silently
     * > re-scopes an access rule."
     *
     * DocUp has no "move a mount"; a mount moves by being detached and
     * attached elsewhere, so both are asked. A `/api/` rule that kept a
     * members-only reference private protects nothing once the reference is
     * mounted at `reference/`, and starts protecting whatever is attached at
     * `api/` next. Nobody touched the rule either time, so the caller must
     * name it: every rule the change re-scopes, by id, or the change is
     * refused with the ids it missed.
     *
     * The version root is skipped: the primary mount sits there, and no
     * attach or detach moves it.
     *
     * @param  list<string>  $confirmed  UUID text
     *
     * @throws CompositionRefused
     */
    private function assertPathRulesConfirmed(ProjectVersion $version, string $mountPath, string $verb, array $confirmed): void
    {
        $project = $version->project;

        if ($mountPath === '' || ! $project instanceof Project) {
            return;
        }

        $missing = array_values(array_diff(
            $this->policies->rulesDependingOnMount($project, $version, $mountPath),
            array_map(static fn (string $id): string => strtolower($id), $confirmed),
        ));

        if ($missing !== []) {
            throw CompositionRefused::of(
                CompositionRejection::PathRulesNeedReconfirmation,
                $verb.' at "'.$mountPath.'" re-scopes reader policy path rules; '
                    .'name each in confirm_path_rules to re-confirm it: '.implode(', ', $missing),
            );
        }
    }

    /** The access level a published mount was validated against (§8.7.7). */
    public function snapshotFor(ComponentMount $mount): AccessLevel
    {
        return $mount->min_access_snapshot;
    }
}
