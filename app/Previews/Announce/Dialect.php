<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews\Announce;

use App\Egress\EgressResponse;
use App\Previews\PreviewAnnouncer;

/**
 * One provider's shape for §8.20.5's status check and comment.
 *
 * 🛑 An interface per provider rather than a `match` in the announcer,
 * because the five do not differ only in URL. GitLab's status states are a
 * different vocabulary from GitHub's; Bitbucket Cloud nests a comment body
 * under `content.raw` where everyone else uses a flat field; Bitbucket
 * Server has no `owner/name` at all, only `projects/KEY/repos/slug`; and
 * updating a comment is `PATCH` at GitHub, `PUT` at GitLab and Bitbucket.
 * Collapsing that into one function is how a provider silently gets another
 * provider's payload and answers 400 — which §8.20.5 then forbids us from
 * telling the build about, so it would be invisible.
 *
 * 🛑 No dialect performs a request or sees a response status. They build
 * {@see AnnouncementCall}s and read bodies. The network, the rate-limit
 * classification and the audit trail belong to
 * {@see PreviewAnnouncer}.
 */
interface Dialect
{
    /**
     * The status check that attaches to the head commit.
     *
     * Null when the provider has no status concept for this state.
     */
    public function status(PreviewAnnouncement $announcement): ?AnnouncementCall;

    /**
     * The call that creates the comment.
     *
     * Its response must carry an identifier {@see self::commentRef()} can
     * read, or a push a day leaves a pull request with thirty comments.
     */
    public function createComment(PreviewAnnouncement $announcement): ?AnnouncementCall;

    /**
     * The call that edits a comment we posted before.
     *
     * Null when the provider cannot edit, in which case nothing is posted on
     * a re-point: §8.20.5 asks for a comment, not for one per push.
     */
    public function updateComment(PreviewAnnouncement $announcement, string $commentRef): ?AnnouncementCall;

    /**
     * The provider's own identifier for the comment it just created.
     *
     * @return string|null null when the response is not the shape expected,
     *                     which is reported rather than guessed at
     */
    public function commentRef(EgressResponse $response): ?string;

    /**
     * The authorisation header this provider wants.
     *
     * 🛑 Separate from {@see AnnouncementCall::$headers} so a credential
     * never sits in a value object that an audit payload or a log line might
     * serialise. `PRIVATE-TOKEN` at GitLab, `Authorization: Bearer`
     * everywhere else — a difference that is load-bearing, because GitLab
     * answers a Bearer token with a 401 that looks exactly like a bad
     * credential.
     *
     * @return array<string, string>
     */
    public function authorise(string $token): array;
}
