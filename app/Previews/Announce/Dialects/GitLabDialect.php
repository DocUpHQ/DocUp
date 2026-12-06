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
 * GitLab's commit status and merge-request note (§8.20.5).
 *
 * Three differences from GitHub, each load-bearing:
 *
 * 🛑 The project path is **URL-encoded into one path segment**:
 * `acme/platform` becomes `acme%2Fplatform`. Sent unencoded it is two
 * segments and GitLab answers 404 for a project it can see perfectly well.
 *
 * 🛑 The credential header is `PRIVATE-TOKEN`, not `Authorization: Bearer`.
 * GitLab accepts Bearer only for OAuth tokens and answers a personal access
 * token sent that way with a 401 — indistinguishable from a revoked
 * credential, so an operator rotates a working token.
 *
 * 🛑 A "note", not a comment, and the status field is `name` rather than
 * `context`.
 */
final readonly class GitLabDialect implements Dialect
{
    public function status(PreviewAnnouncement $announcement): AnnouncementCall
    {
        return AnnouncementCall::json(
            method: 'POST',
            url: $this->project($announcement).'/statuses/'.$announcement->headSha,
            payload: array_filter([
                'state' => $this->state($announcement->state),
                'name' => $announcement->context(),
                'target_url' => $announcement->url,
                'description' => $announcement->state->description(),
            ], static fn (?string $value): bool => $value !== null),
        );
    }

    public function createComment(PreviewAnnouncement $announcement): AnnouncementCall
    {
        return AnnouncementCall::json(
            method: 'POST',
            url: $this->project($announcement).'/merge_requests/'.$announcement->number.'/notes',
            payload: ['body' => $announcement->body()],
            yieldsCommentRef: true,
        );
    }

    public function updateComment(PreviewAnnouncement $announcement, string $commentRef): AnnouncementCall
    {
        return AnnouncementCall::json(
            method: 'PUT',
            url: $this->project($announcement).'/merge_requests/'.$announcement->number
                .'/notes/'.$commentRef,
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
        return ['PRIVATE-TOKEN' => $token];
    }

    /** The project, encoded as GitLab's single-segment identifier. */
    private function project(PreviewAnnouncement $announcement): string
    {
        return $announcement->apiBase.'/api/v4/projects/'
            .rawurlencode($announcement->repositoryFullName);
    }

    /**
     * §8.20.5's state in GitLab's vocabulary.
     *
     * 🛑 `pending|running|success|failed|canceled` — and `failure` is not
     * among them, which is the trap: GitHub's word for the same thing is one
     * letter different and GitLab answers the wrong one with a 400.
     */
    private function state(AnnouncementState $state): string
    {
        return match ($state) {
            AnnouncementState::Pending => 'running',
            AnnouncementState::Ready, AnnouncementState::Removed => 'success',
            AnnouncementState::Failed => 'failed',
        };
    }
}
