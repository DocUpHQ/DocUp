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
 * Bitbucket Cloud's build status and pull-request comment (§8.20.5).
 *
 * 🛑 `url` is **required** on a build status here, where GitHub and GitLab
 * treat the target as optional. This is why
 * {@see PreviewAnnouncement::body()} gives the preview link while the build
 * is still running rather than withholding it until publication: one
 * provider needing a URL in every state is cheaper to satisfy than two
 * announcement shapes.
 *
 * 🛑 The comment body nests under `content.raw`. A flat `text` or `body`
 * field is rejected, and an `html` key is rejected too (verified against the
 * API's own error, 2026-12-06) — `raw` is the only field that works.
 */
final readonly class BitbucketCloudDialect implements Dialect
{
    public function status(PreviewAnnouncement $announcement): AnnouncementCall
    {
        return AnnouncementCall::json(
            method: 'POST',
            url: $this->repository($announcement).'/commit/'.$announcement->headSha.'/statuses/build',
            payload: array_filter([
                'key' => $announcement->context(),
                'state' => $this->state($announcement->state),
                'name' => 'DocUp preview',
                'url' => $announcement->url,
                'description' => $announcement->state->description(),
            ], static fn (?string $value): bool => $value !== null),
        );
    }

    public function createComment(PreviewAnnouncement $announcement): AnnouncementCall
    {
        return AnnouncementCall::json(
            method: 'POST',
            url: $this->repository($announcement).'/pullrequests/'.$announcement->number.'/comments',
            payload: ['content' => ['raw' => $announcement->body()]],
            yieldsCommentRef: true,
        );
    }

    public function updateComment(PreviewAnnouncement $announcement, string $commentRef): AnnouncementCall
    {
        return AnnouncementCall::json(
            method: 'PUT',
            url: $this->repository($announcement).'/pullrequests/'.$announcement->number
                .'/comments/'.$commentRef,
            payload: ['content' => ['raw' => $announcement->body()]],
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
        return ['Authorization' => 'Bearer '.$token];
    }

    private function repository(PreviewAnnouncement $announcement): string
    {
        return $announcement->apiBase.'/2.0/repositories/'.$announcement->repositoryFullName;
    }

    /**
     * §8.20.5's state in Bitbucket Cloud's vocabulary.
     *
     * 🛑 Upper case, and a different set again:
     * `INPROGRESS|SUCCESSFUL|FAILED|STOPPED`. `SUCCESS` and `IN_PROGRESS`
     * are both plausible and both wrong.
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
