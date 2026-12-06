<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews\Announce\Dialects;

use App\Egress\EgressResponse;
use App\Previews\Announce\AnnouncementCall;
use App\Previews\Announce\AnnouncementState;
use App\Previews\Announce\Dialect;
use App\Previews\Announce\PreviewAnnouncement;

/**
 * Bitbucket Data Center's build status and pull-request comment (§8.20.5).
 *
 * 🛑 No `owner/name` exists here. `BitbucketServerPayload` assembles
 * `PROJECTKEY/slug` from `project.key` and `slug` precisely so this class
 * can split it again — its own comment says the value is "handed back to the
 * provider's own API", and this is that moment.
 *
 * 🛑 **The build-status path moved.** `/rest/build-status/1.0/commits/{sha}`
 * is the path most integrations still use and is in Atlassian's *deprecated*
 * group for current releases; the documented endpoint is
 * `/rest/api/1.0/projects/{key}/repos/{slug}/commits/{sha}/builds`, added in
 * Bitbucket 7.4 (verified against Atlassian's "Updating build status for
 * commits" how-to, 2026-12-06, which requires `state`, `key` and `url` and
 * treats every other field as optional). The modern path is used here. An
 * installation older than 7.4 therefore gets a 404, which §8.20.5 degrades
 * — the operator sees the audit event and the build is unaffected — and
 * that is the honest trade: the alternative is writing to an endpoint
 * Atlassian has deprecated.
 */
final readonly class BitbucketServerDialect implements Dialect
{
    public function status(PreviewAnnouncement $announcement): ?AnnouncementCall
    {
        $repository = $this->repository($announcement);

        if ($repository === null) {
            return null;
        }

        return AnnouncementCall::json(
            method: 'POST',
            url: $repository.'/commits/'.$announcement->headSha.'/builds',
            payload: array_filter([
                'key' => $announcement->context(),
                'state' => $this->state($announcement->state),
                'url' => $announcement->url ?? '',
                'name' => 'DocUp preview',
                'description' => $announcement->state->description(),
            ], static fn (?string $value): bool => $value !== null),
        );
    }

    public function createComment(PreviewAnnouncement $announcement): ?AnnouncementCall
    {
        $repository = $this->repository($announcement);

        if ($repository === null) {
            return null;
        }

        return AnnouncementCall::json(
            method: 'POST',
            url: $repository.'/pull-requests/'.$announcement->number.'/comments',
            payload: ['text' => $announcement->body()],
            yieldsCommentRef: true,
        );
    }

    /**
     * Nothing. Bitbucket Data Center cannot edit a comment from what DocUp
     * stores.
     *
     * 🛑 A `PUT` to a comment requires the comment's current `version` for
     * optimistic locking, and sending it without one is a 400. DocUp stores
     * the identifier (`version_previews.comment_external_ref`) and not the
     * version, so an edit would need a GET first — a third call against the
     * same rate limit §8.20.5 is about, on every push.
     *
     * Returning null means a re-point posts **no** comment here rather than
     * a second one. §8.20.5 asks for "a build comment", not one per push,
     * and the status check still moves with every commit, which is where a
     * reviewer looks for the current state. Storing the version alongside
     * the identifier would lift this; it is a follow-up, not a defect to
     * paper over with comment spam.
     */
    public function updateComment(PreviewAnnouncement $announcement, string $commentRef): ?AnnouncementCall
    {
        return null;
    }

    public function commentRef(EgressResponse $response): ?string
    {
        $body = $response->json();
        $id = $body['id'] ?? null;

        return is_int($id) || is_string($id) ? (string) $id : null;
    }

    public function authorise(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * The repository's REST prefix, or null when the name is not splittable.
     *
     * Null rather than a guess: a full name with no `/` is a payload this
     * code did not expect, and constructing a URL from half of it would send
     * a comment to whatever that path happens to address.
     */
    private function repository(PreviewAnnouncement $announcement): ?string
    {
        $parts = explode('/', $announcement->repositoryFullName);

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        return $announcement->apiBase.'/rest/api/1.0/projects/'.rawurlencode($parts[0])
            .'/repos/'.rawurlencode($parts[1]);
    }

    /**
     * §8.20.5's state in Bitbucket Data Center's vocabulary.
     *
     * `INPROGRESS|SUCCESSFUL|FAILED|CANCELLED|UNKNOWN` — Bitbucket Cloud's
     * set plus `CANCELLED` and `UNKNOWN`, and without Cloud's `STOPPED`.
     * Two Atlassian products, two enumerations.
     */
    private function state(AnnouncementState $state): string
    {
        return match ($state) {
            AnnouncementState::Pending => 'INPROGRESS',
            AnnouncementState::Ready, AnnouncementState::Removed => 'SUCCESSFUL',
            AnnouncementState::Failed => 'FAILED',
        };
    }
}
