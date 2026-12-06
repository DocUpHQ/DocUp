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
use App\Previews\PreviewAnnouncer;

/**
 * GitHub's commit-status and issue-comment shapes (§8.20.5).
 *
 * 🛑 This one dialect serves **three** providers. Gitea's API is a
 * deliberate GitHub clone and Forgejo is a Gitea fork, so all three take the
 * same paths and the same bodies; they differ only in the API base, which
 * {@see PreviewAnnouncer} computes — `api.github.com`,
 * `{host}/api/v3` for Enterprise Server, `{host}/api/v1` for Gitea and
 * Forgejo. Writing three identical classes would have made that difference
 * look like three independent opinions instead of one.
 *
 * A **commit status** rather than a check run. §8.20.5 says "status checks"
 * without naming a mechanism, and a check run needs a GitHub App
 * installation token — which §8.20 does not require an operator to have,
 * because `repository_credentials` also carries `pat` and `oauth` kinds. A
 * commit status works with all three and renders in the same place.
 */
final readonly class GitHubDialect implements Dialect
{
    public function status(PreviewAnnouncement $announcement): AnnouncementCall
    {
        return AnnouncementCall::json(
            method: 'POST',
            url: $announcement->apiBase.'/repos/'.$announcement->repositoryFullName
                .'/statuses/'.$announcement->headSha,
            payload: array_filter([
                'state' => $this->state($announcement->state),
                'target_url' => $announcement->url,
                'description' => $announcement->state->description(),
                'context' => $announcement->context(),
            ], static fn (?string $value): bool => $value !== null),
        );
    }

    public function createComment(PreviewAnnouncement $announcement): AnnouncementCall
    {
        return AnnouncementCall::json(
            method: 'POST',
            url: $announcement->apiBase.'/repos/'.$announcement->repositoryFullName
                .'/issues/'.$announcement->number.'/comments',
            payload: ['body' => $announcement->body()],
            yieldsCommentRef: true,
        );
    }

    public function updateComment(PreviewAnnouncement $announcement, string $commentRef): AnnouncementCall
    {
        /*
         * 🛑 `/issues/comments/{id}`, with no issue number in the path. The
         * plausible-looking `/issues/{number}/comments/{id}` does not exist
         * at GitHub and answers 404 — which §8.20.5 forbids us from failing
         * the build over, so it would degrade silently and a pull request
         * would accumulate one comment per push while every test passed.
         */
        return AnnouncementCall::json(
            method: 'PATCH',
            url: $announcement->apiBase.'/repos/'.$announcement->repositoryFullName
                .'/issues/comments/'.$commentRef,
            payload: ['body' => $announcement->body()],
        );
    }

    public function commentRef(EgressResponse $response): ?string
    {
        $body = $response->json();
        $id = $body['id'] ?? null;

        return is_int($id) || is_string($id) ? (string) $id : null;
    }

    public function authorise(string $token): array
    {
        return [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/vnd.github+json',
        ];
    }

    /**
     * §8.20.5's state in GitHub's vocabulary: `error|failure|pending|success`.
     *
     * `Removed` maps to `success` rather than to a failure or an error. The
     * pull request is closed; a red check on a closed pull request is noise
     * that outlives the thing it describes, and GitHub shows the last status
     * for a context indefinitely.
     */
    private function state(AnnouncementState $state): string
    {
        return match ($state) {
            AnnouncementState::Pending => 'pending',
            AnnouncementState::Ready, AnnouncementState::Removed => 'success',
            AnnouncementState::Failed => 'failure',
        };
    }
}
