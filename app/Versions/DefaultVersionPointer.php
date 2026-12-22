<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Versions;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Seo\RegenerateAfterAuthorisation;
use App\Support\Invalidation;

/**
 * §8.6.14's explicit pointer, and what happens when its target goes away.
 *
 * > "🛑 The system MUST hold the default version as an explicit stored
 * > pointer on the project, not as a derived value, because §8.9.7's
 * > empty-path redirect, §8.6.11's `/page/<filename>` resolution and
 * > §8.11.5's 404 chain all depend on it. The pointer MUST be settable by
 * > an operator and by an automation rule, MUST be **re-pointed
 * > automatically with an audit event** when its target is deleted or
 * > deactivated, and MUST have a stated fallback order when unset."
 *
 * 🛑 **Stored, and this class never derives it on read.** `SnapshotProject`
 * reads the column; nothing computes a default on the serving path. What
 * this class does is move the pointer when the thing it points at stops
 * being servable — which is a write, happening once, rather than a
 * computation happening on every request that omits a version.
 *
 * 🛑 **The fallback order is stated here because §8.6.14 requires one, and
 * it deliberately does not end in "the first row".** A project with no
 * servable version has no default, and `/` then 404s rather than
 * redirecting somewhere arbitrary. An arbitrary redirect is worse: it is a
 * URL a reader bookmarks that changes meaning the next time a version is
 * created.
 */
final readonly class DefaultVersionPointer
{
    /**
     * §8.6.14's fallback order, applied when the pointer is unset or dead.
     *
     * 1. `latest`, because that is what a reader following a link from a
     *    project's front page expects and what Read the Docs does;
     * 2. `stable`, for a project that publishes releases and no tip;
     * 3. nothing.
     *
     * 🛑 Step 3 is not "the newest version". The two channels are already
     * the project's own statement about which version matters, derived by
     * §8.6.4's rules from the operator's own configuration — reaching past
     * them to a version nobody nominated would be this class inventing a
     * policy where §8.6.4 already has one.
     */
    public function fallbackFor(Project $project, ChannelOutcome $channels): ?ProjectVersion
    {
        foreach ([$channels->latest, $channels->stable] as $candidate) {
            if ($candidate instanceof ProjectVersion && $candidate->active) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * §8.6.14's operator half: point the default at a named version.
     *
     * 🛑 **§8.6.14 asks for three behaviours.** The sentence quoted in this
     * class's docblock is "The pointer MUST be settable by an operator
     * **and** by an automation rule, MUST be re-pointed automatically with an
     * audit event…". The operator half and an automation rule both write
     * through here, so each bumps `routing_epoch`, and `docup:import:rtd`
     * calls the operator half to reproduce a Read the Docs project's
     * `stable`/`latest` pointers. A test that wants a default pointer calls
     * this too: one that sets the column itself cannot notice a missing write
     * path.
     *
     * Returns true when the pointer moved, false when it already named this
     * version — a no-op write would be a routing-cache flush any caller
     * could trigger in a loop, which is the same reason
     * `Projects::setVisibility()` returns early.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws VersionRefused when the version belongs to another project, or
     *                        is not active
     */
    public function set(Project $project, ProjectVersion $version, ?string $actorId = null): bool
    {
        if ($version->project_id !== $project->id) {
            throw VersionRefused::of(VersionRejection::NotInProject, $version->slug);
        }

        /*
         * 🛑 Refused rather than written, because {@see self::currentTarget()}
         * treats a pointer at an inactive version as dead: the next
         * `reconcile()` — which runs after any deactivation, wipe or
         * disappeared ref — would move it straight back off. A write that the
         * next scheduled pass silently undoes is worse than a refusal,
         * because the operator sees it succeed.
         */
        if (! $version->active) {
            throw VersionRefused::of(VersionRejection::DefaultMustBeActive, $version->slug);
        }

        if ($project->default_version_id === $version->id) {
            return false;
        }

        $previous = $project->default_version_id;

        $project->forceFill(['default_version_id' => $version->id])->save();

        Audit::record(
            action: 'version.default_set',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $project->organisation_id,
            actorId: $actorId,
            subjectType: 'project',
            subjectId: $project->id,
            payload: [
                'from' => $previous === null ? null : bin2hex($previous),
                'to' => bin2hex($version->id),
                'slug' => $version->slug,
            ],
        );

        /*
         * 🛑 The half the automation path was missing. `default_version_id` is
         * selected into the routing snapshot and cached on the routing epoch
         * (§8.9.10), and §8.9.7's empty-path redirect reads it — so without
         * this bump `/` goes on redirecting to the previous default for the
         * snapshot's whole TTL while the column says otherwise.
         */
        Invalidation::bumpRouting(
            projectId: $project->id,
            cause: 'version pointer change',
            organisationId: $project->organisation_id,
            actorId: $actorId,
        );

        // §8.11.6: under `single_version` the default is the only version with an
        // address, so it decides what the sitemap and `llms.txt` list (RM-407).
        RegenerateAfterAuthorisation::schedule($project->id);

        return true;
    }

    /**
     * Re-point the default if it no longer names a usable version.
     *
     * Returns true when the pointer moved. Called after anything that can
     * make a version unusable — a deactivation, a wipe, a ref that
     * disappeared — rather than on read, because §8.6.14's whole point is
     * that the pointer is a stored fact.
     *
     * @param  list<ProjectVersion>  $versions
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     */
    public function reconcile(
        Project $project,
        array $versions,
        ChannelOutcome $channels,
        ?string $actorId = null,
    ): bool {
        $current = $this->currentTarget($project, $versions);

        if ($current instanceof ProjectVersion) {
            return false;
        }

        $replacement = $this->fallbackFor($project, $channels);

        if ($project->default_version_id === $replacement?->id) {
            return false;
        }

        $previous = $project->default_version_id;

        $project->forceFill(['default_version_id' => $replacement?->id])->save();

        /*
         * 🛑 §8.6.14 asks for the audit event by name, and the reason is
         * that this is a change nobody made. An operator who finds `/`
         * landing somewhere new needs to be able to discover that the
         * version it used to point at was deactivated, and when.
         */
        Audit::record(
            action: 'version.default_repointed',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $project->organisation_id,
            actorId: $actorId,
            subjectType: 'project',
            subjectId: $project->id,
            payload: [
                'from' => $previous === null ? null : bin2hex($previous),
                'to' => $replacement === null ? null : bin2hex($replacement->id),
                'slug' => $replacement?->slug,
                'reason' => 'the previous default is no longer active',
            ],
        );

        Invalidation::bumpRouting(
            projectId: $project->id,
            cause: 'version pointer change',
            organisationId: $project->organisation_id,
            actorId: $actorId,
        );

        // §8.11.6: under `single_version` the default is the only version with an
        // address, so it decides what the sitemap and `llms.txt` list (RM-407).
        RegenerateAfterAuthorisation::schedule($project->id);

        return true;
    }

    /**
     * The version the pointer names, if it is still usable.
     *
     * 🛑 `active` only, not `published`. A project whose default version is
     * active and has nothing published yet is a project mid-setup, and
     * re-pointing away from it the moment it is created would fight the
     * operator — the empty-path redirect answers that case with a 404 from
     * `SnapshotProject::defaultVersion()`, which is the honest answer and
     * not a reason to move the pointer.
     *
     * @param  list<ProjectVersion>  $versions
     */
    private function currentTarget(Project $project, array $versions): ?ProjectVersion
    {
        if ($project->default_version_id === null) {
            return null;
        }

        foreach ($versions as $version) {
            if ($version->id === $project->default_version_id) {
                return $version->active ? $version : null;
            }
        }

        return null;
    }
}
