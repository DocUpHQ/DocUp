<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks;

use App\Previews\PreviewRequest;

/**
 * One pull-request delivery, normalised (§8.20.5).
 *
 * The provider-level twin of {@see PushEvent}: it carries the provider's own
 * identifiers because the adapter cannot resolve them, and the webhook path
 * turns it into an {@see PreviewRequest} once it has found the
 * `repositories` row.
 *
 * 🛑 `fromFork` is computed by the adapter from whichever field that provider
 * actually sends, and it is the one field here with a security consequence
 * (§8.20.2). Each adapter states how it decided, because the five providers
 * do not agree: GitHub has `head.repo.fork` *and* a repository-id comparison,
 * GitLab has neither on the merge-request hook and needs the project ids
 * compared, and Bitbucket Server calls the whole idea something else.
 *
 * 🛑 Unknown means fork. Where an adapter cannot tell, it says `true`: the
 * consequence of guessing "not a fork" is handing an outside contributor's
 * commit the repository's credentials, and the consequence of guessing "fork"
 * is a build without credentials, which fails visibly and is fixable.
 */
final readonly class PullRequestEvent
{
    /**
     * @param  string|null  $repositoryIdentifier  the provider's own repository id
     * @param  string  $repositoryFullName  `owner/name` as the provider spells it
     * @param  int  $number  the pull request number, as readers of the provider see it
     * @param  string  $headSha  unvalidated; the caller checks it is a SHA
     * @param  bool  $fromFork  🛑 §8.20.2; true when unknown
     */
    public function __construct(
        public ?string $deliveryId,
        public ?string $repositoryIdentifier,
        public string $repositoryFullName,
        public int $number,
        public PullRequestAction $action,
        public string $headRef,
        public string $headSha,
        public bool $fromFork,
        public ?string $baseRef = null,
        public ?string $title = null,
    ) {}

    /**
     * Whether this delivery is complete enough to act on.
     *
     * 🛑 Checked here rather than at each adapter, so a provider that starts
     * omitting a field produces a dropped delivery rather than a preview
     * pinned to the empty string — which would clone the base version's
     * mounts and re-pin one of them to nothing, and then build whatever the
     * default branch happens to be while reporting it as the pull request.
     */
    public function isActionable(): bool
    {
        if ($this->number <= 0 || $this->repositoryFullName === '') {
            return false;
        }

        if (! $this->action->opensPreview()) {
            /* A close needs no commit: the preview is identified by number. */
            return true;
        }

        return $this->headRef !== '' && self::looksLikeCommit($this->headSha);
    }

    /**
     * Lowercase hex, 7 to 40 characters.
     *
     * 🛑 **Not 40, and that was the first version of this check.** Bitbucket
     * Cloud's `pullrequest:*` payloads carry a **12**-character
     * `source.commit.hash` where its own `repo:push` payloads carry 40 —
     * both lengths appear on one page of Atlassian's documentation, measured
     * 2026-12-04. A 40-only check here would have discarded every Bitbucket
     * Cloud pull-request delivery as malformed, and the symptom would have
     * been "previews work on four providers", with no error recorded against
     * the fifth because an unactionable delivery is answered 202 by design.
     *
     * The floor is 7 because that is git's own shortest abbreviation, and an
     * abbreviation is still a usable key for §8.20.5's status check. What it
     * is *not* usable for is `git fetch`, which demands a full object id —
     * see {@see PreviewRequest::headShaIsComplete()}.
     */
    private static function looksLikeCommit(string $sha): bool
    {
        return preg_match('/^[0-9a-f]{7,40}$/', $sha) === 1;
    }
}
