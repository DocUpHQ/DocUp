<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews;

use App\Builds\Exceptions\RunSpecificationRefused;
use App\Models\Project;
use App\Models\VersionPreview;
use App\Support\Refusal;

/**
 * A preview that cannot be created, with a reason code (§8.20).
 *
 * 🛑 A reason code rather than a message to match on, for the same reason
 * {@see RunSpecificationRefused} carries one: the
 * webhook path turns these into a provider status check, and a status check
 * keyed on wording breaks the moment the wording improves.
 *
 * Both refusals here are states, not attacks. A project with nothing to clone
 * is a project nobody has built yet, and a preview whose version has been
 * deleted underneath it is a race with a purge. Neither should reach an
 * operator as a stack trace.
 */
final class PreviewRefused extends \RuntimeException implements Refusal
{
    private function __construct(
        /** The second half of the `preview.<reason>` identifier. */
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * §8.20.1 clones a base version's mounts, and there is no base version.
     *
     * This is the ordinary state of a project whose first build has not run,
     * so it is reported as "nothing to preview yet" rather than as an error:
     * a pull request opened against a brand-new project would otherwise fail
     * its checks for a reason the author cannot act on.
     */
    public static function noBaseVersion(Project $project, PreviewRequest $request): self
    {
        return new self(
            'no_base_version',
            "project {$project->slug} has no active version to clone for "
            ."{$request->repositoryFullName}#{$request->number} (§8.20.1)",
        );
    }

    /**
     * Both candidate slugs are occupied.
     *
     * 🛑 A refusal rather than an insert that throws. Reaching here needs
     * two repositories of one project whose {@see PreviewRequest::$repositoryId}
     * hashes collide in twelve hex characters *and* a pull request of the
     * same number in both, so it is somewhere near impossible — but the
     * alternative to naming it is a `QueryException` surfacing from
     * `openOrUpdate()`, which the retry would then run a second time and
     * fail identically. A named reason reaches the status check; a
     * constraint violation reaches the log as a stack trace.
     */
    public static function slugTaken(Project $project, PreviewRequest $request): self
    {
        return new self(
            'slug_taken',
            "both `{$request->versionSlug()}` and `{$request->qualifiedVersionSlug()}` are "
            ."already version slugs of project {$project->slug} (§8.20.1)",
        );
    }

    /**
     * The preview hostname is already proven to another organisation.
     *
     * 🛑 A refusal, and never a fall back to serving from the other
     * tenant's host. Project slugs are unique per organisation, so two
     * tenants may each own a project called `docs`; under one shared
     * preview apex their pull request 41s want the same hostname. §8.10.5's
     * unique index over proven claims decides it first-come, and the loser
     * is told so. The alternative — an unproven row, which that index does
     * not see — would leave both tenants servable on one hostname and let
     * `RoutingSnapshotLoader` pick by row order.
     */
    public static function hostTaken(string $host): self
    {
        return new self(
            'host_taken',
            "preview host {$host} is already claimed by another organisation (§8.10.5, §8.20.1)",
        );
    }

    /**
     * The preview row outlived the version it points at.
     *
     * 🛑 Reported rather than repaired. Recreating the version here would
     * resurrect documentation that something deliberately removed — a purge,
     * a project deletion, an operator — and §8.20.4's expiry is exactly such
     * a removal. The preview row is the thing that is wrong, and a human or
     * the purge sweep should remove it.
     */
    public static function versionVanished(VersionPreview $preview): self
    {
        return new self(
            'version_vanished',
            "preview {$preview->repository_full_name}#{$preview->number} points at "
            .'a project version that no longer exists (§8.20.4)',
        );
    }

    /**
     * §8.19.1's stable identifier, `preview.<reason>`.
     */
    public function identifier(): string
    {
        return 'preview.'.$this->reason;
    }
}
