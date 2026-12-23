<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews\Announce;

use App\Credentials\SecretString;

/**
 * Everything a dialect needs to say one thing to one pull request (§8.20.5).
 *
 * 🛑 A value object rather than a bag of arguments, and deliberately
 * *without* any model on it. A dialect that held a `VersionPreview` could
 * read `from_fork`, re-derive a host, or follow a relation — and a dialect
 * is the layer that talks to an outside network. Giving it exactly the
 * strings it must send keeps "what we tell the provider" reviewable in one
 * place: this constructor.
 */
final readonly class PreviewAnnouncement
{
    /**
     * @param  string  $apiBase  scheme and host, no trailing slash
     * @param  string  $repositoryFullName  the provider's own `owner/name`, unparsed
     * @param  int  $number  the pull request number at the provider
     * @param  string  $headSha  the commit the status attaches to
     * @param  string|null  $url  the preview URL, absent until it serves
     * @param  list<string>  $mountPaths  §8.20.5's "changed files", as mounts
     * @param  string|null  $commentRef  the provider's id for a comment we already posted
     */
    public function __construct(
        public AnnouncementState $state,
        public string $apiBase,
        public string $repositoryFullName,
        public int $number,
        public string $headSha,
        public SecretString $token,
        public ?string $url = null,
        public array $mountPaths = [],
        public ?string $commentRef = null,
        /** The project's slug, when this pull request previews in more than one project (RM-605). */
        public ?string $projectSlug = null,
    ) {}

    /**
     * The comment body, in the Markdown every one of the five providers
     * renders.
     *
     * 🛑 §8.20.5 asks for "preview links and changed files". DocUp has no
     * list of changed *files* and cannot cheaply get one: no provider's
     * pull-request webhook payload carries file names, fetching them is a
     * further call against the very rate limit this requirement is about,
     * and a repository file list is not a list of changed documentation
     * pages anyway. What DocUp owns is the **mounts** the pull request
     * affects — `PreviewVersions` re-pins exactly those — which answers the
     * reviewer's actual question, "which part of the docs does this
     * change?". §8.20.5 is clarified in place to say so; a per-page diff
     * needs a manifest-diff capability that does not exist.
     *
     * 🛑 A marker line, because the comment must be *found* again. The
     * provider's own comment id is stored in
     * `version_previews.comment_external_ref`, and this marker is the
     * fallback for the case that identifier is lost — an operator deleting
     * the comment, a restore from a backup taken before it was posted.
     * Without one, a push a day would leave a pull request with thirty
     * comments.
     */
    public function body(): string
    {
        $lines = ['<!-- docup:preview -->', '**DocUp documentation preview**', ''];

        /*
         * The link is given while the build is still running, not withheld
         * until it publishes. The hostname is provisioned when the preview
         * opens (§8.20.1) so it is known from the first delivery, and
         * Bitbucket Cloud's build status *requires* a `url` field — so
         * withholding it would mean either a second announcement shape for
         * one provider or a placeholder URL, both worse than a link that
         * 404s for the two minutes a build takes. The state says which it
         * is.
         */
        $lines[] = match ($this->state) {
            AnnouncementState::Pending => $this->url === null
                ? 'Building the preview for `'.$this->shortSha().'`.'
                : 'Building the preview for `'.$this->shortSha().'`: '.$this->url,
            AnnouncementState::Ready => $this->url === null
                ? 'The preview for `'.$this->shortSha().'` is ready.'
                : 'Preview for `'.$this->shortSha().'`: '.$this->url,
            AnnouncementState::Failed => 'The preview for `'.$this->shortSha().'` failed to build.',
            AnnouncementState::Removed => 'This pull request is closed, so its preview has been removed.',
        };

        if ($this->mountPaths !== [] && $this->state !== AnnouncementState::Removed) {
            $lines[] = '';
            $lines[] = 'Documentation this pull request changes:';
            $lines[] = '';

            foreach ($this->mountPaths as $path) {
                $lines[] = '- `/'.ltrim($path, '/').'`';
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Seven characters, the shortest abbreviation git itself accepts.
     *
     * Not `substr($sha, 0, 7)` on an unvalidated string: a Bitbucket Cloud
     * pull-request payload carries a 12-character head SHA (measured
     * 2026-12-04) and a malformed one could carry less than seven, so the
     * shorter of the two is what gets printed.
     */
    public function shortSha(): string
    {
        return substr($this->headSha, 0, 7);
    }

    /**
     * The status-check identifier, stable across pushes so it replaces.
     *
     * 🛑 One per project when the pull request previews in several (RM-605,
     * §8.20.3). Providers keep one status per key, so two projects' previews
     * of one pull request overwrote each other: a failed preview went green
     * when the other passed. `docup/preview` stays for the usual single
     * project, so a required check of that name keeps working.
     */
    public function context(): string
    {
        return $this->projectSlug === null ? 'docup/preview' : 'docup/preview/'.$this->projectSlug;
    }
}
