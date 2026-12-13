<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews;

/**
 * One pull request, as five providers agree on it.
 *
 * 🛑 A value object rather than a provider payload, because §8.20 has to hold
 * identically for GitHub's `pull_request`, GitLab's `merge_request`, Gitea's
 * near-copy of GitHub's and Bitbucket's two incompatible shapes. The
 * adapters' job is to produce one of these; everything after this point is
 * provider-agnostic and therefore testable without a payload fixture per
 * provider per event.
 *
 * 🛑 `repositoryId` is the link, not `repositoryFullName`. The name is the
 * provider's string and is kept only for addressing the provider again and
 * for the comment; matching a mount on it would mean parsing five providers'
 * spellings of `owner/name` and comparing them against a normalised clone
 * URL, which is a string-equality bug waiting for a vanity host or a trailing
 * `.git`. The webhook path has already resolved a `repositories` row by the
 * time it builds one of these, so the resolved identity is what travels.
 *
 * {@see PreviewVersions} is the only consumer.
 */
final readonly class PreviewRequest
{
    /**
     * @param  string  $repositoryId  raw 16 bytes; 🛑 the authoritative link to the repository
     * @param  string  $provider  the integration's provider key, e.g. `github`
     * @param  string  $repositoryFullName  the provider's own `owner/name`, unparsed
     * @param  int  $number  the pull request number at the provider
     * @param  string  $headRef  the source branch name
     * @param  string  $headSha  the head commit as the provider identified it: 7-40 lowercase hex characters, abbreviated on Bitbucket Cloud
     * @param  bool  $fromFork  🛑 §8.20.2: whether the head is outside the base repository
     * @param  string|null  $baseRef  the target branch, where the provider sent one
     * @param  string|null  $integrationId  raw 16 bytes, or null for a generic delivery
     */
    public function __construct(
        public string $repositoryId,
        public string $provider,
        public string $repositoryFullName,
        public int $number,
        public string $headRef,
        public string $headSha,
        public bool $fromFork,
        public ?string $baseRef = null,
        public ?string $integrationId = null,
    ) {}

    /**
     * The version slug a preview is served under.
     *
     * 🛑 `pr-<number>`, and the shape is not cosmetic. `HostMatcher` splits a
     * preview label on its **last** `--` to recover `<project>--<version>`,
     * so a version slug containing `--` would be attributed to the wrong
     * project. A decimal number cannot contain one.
     *
     * Deliberately not derived from `headRef`: a branch called
     * `feature--login` would produce exactly that collision, and a branch
     * name is attacker-chosen on a fork pull request.
     */
    public function versionSlug(): string
    {
        return 'pr-'.$this->number;
    }

    /**
     * The same slug, discriminated by repository.
     *
     * 🛑 §8.7's whole point is that one project composes several
     * repositories, and `pr-41` is a number each of them issues
     * independently. A composed project receiving pull request 41 from two
     * of its repositories therefore produces two previews — the
     * `version_previews` unique index is on the repository too, so both rows
     * are correct — and two `project_versions` inserts with the same slug,
     * the second of which violates `project_versions_slug_unique` on
     * `(project_id, language, slug)`. The delivery would fail with a
     * database error, on the ordinary multi-repository setup this product
     * exists to support.
     *
     * Used only when the preferred slug is taken, so the single-repository
     * case — nearly all of them — keeps the readable `pr-41`.
     *
     * 🛑 **Hashed, not the identifier's own leading bytes**, and this was a
     * real defect in the first version of this method. A UUIDv7 begins with
     * a 48-bit millisecond timestamp, so its first eight hex characters are
     * the high 32 bits of that timestamp and are *identical* for every
     * repository created inside the same ~50-day window. Two repositories
     * registered in the same month would therefore have produced the same
     * "discriminated" slug and the second insert would still have violated
     * `project_versions_slug_unique` — the bug this method exists to avoid,
     * reintroduced by the fix for it. SHA-256 spreads all 128 bits over the
     * twelve characters kept, which is stable for the life of the
     * repository (so a re-delivery resolves to the same slug) and short
     * enough to stay inside `slug`'s 80 characters.
     *
     * 🛑 A single hyphen, never `--`. `HostMatcher` recovers
     * `<project>--<version>` by splitting a preview label on its **last**
     * `--`, so a `--` here would move the boundary and attribute the request
     * to a different project.
     */
    public function qualifiedVersionSlug(): string
    {
        return $this->versionSlug().'-'.substr(hash('sha256', $this->repositoryId), 0, 12);
    }

    /**
     * Whether {@see self::$headSha} is a full object id.
     *
     * 🛑 It is not always. Bitbucket Cloud's pull-request payloads carry a
     * 12-character abbreviation where its push payloads carry 40 (measured
     * 2026-12-04 against Atlassian's own documentation, which shows both
     * lengths on one page). That matters to anything that would hand the
     * value to git: `git fetch <remote> <sha>` requires a **full** object
     * id, and an abbreviation is rejected by the wire protocol rather than
     * expanded. It does not matter to §8.20.5's status check, which is keyed
     * by whatever string the provider gave.
     *
     * The re-pinned mount matches builds by commit prefix (`PinnedCommit`),
     * which an abbreviation satisfies; anything that hands the value to git
     * must consult this first.
     */
    public function headShaIsComplete(): bool
    {
        return preg_match('/^[0-9a-f]{40}$/', $this->headSha) === 1;
    }
}
