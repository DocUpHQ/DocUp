<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

/**
 * What an import did, and everything about it an operator has to read.
 *
 * 🛑 **The report is the deliverable, not a log line.** §8.21.1 asks for seven
 * kinds of thing to cross: projects, versions, redirects, domains, subprojects,
 * translations and maintainers. Four of the seven cannot cross completely, and
 * each for a reason that is a property of Read the Docs rather than of this
 * code:
 *
 *  - **maintainers** carry no email address anywhere in API v3, so an
 *    invitation needs an address the operator supplies;
 *  - **domains** have no API endpoint at all, so only the one visible in
 *    `urls.documentation` can be found;
 *  - some **redirects** have no §8.11.2 equivalent, or target a host this
 *    organisation has not proven, which §8.11.2 refuses at save time;
 *  - a **version** whose slug is a language code is unreachable under
 *    §8.6.9's `lang_and_version` grammar and §8.6.6 refuses it.
 *
 * A migration that silently does four fifths of the job is worse than one that
 * stops, because the operator points DNS at it and learns the rest from
 * readers. So every one of those becomes a **finding** with the subject it
 * concerns, the findings go in `--json` as well as on the terminal, and
 * {@see self::hasFindings()} is what makes the command exit non-zero.
 */
final class ImportReport
{
    /** @var list<array<string, mixed>> */
    private array $projects = [];

    /** @var list<array<string, string>> */
    private array $collections = [];

    /** @var list<array<string, string>> */
    private array $findings = [];

    /** @var list<array{project: string, username: string, email: string, url: string|null, expires_at: string|null}> */
    private array $invitations = [];

    /**
     * @param  string  $source  where the import read from, as the operator named it
     * @param  string  $organisation  the organisation it imported into
     * @param  bool  $dryRun  whether it only said what it would write
     */
    public function __construct(
        public readonly string $source,
        public readonly string $organisation,
        public readonly bool $dryRun,
    ) {}

    /** @param  array<string, mixed>  $facts */
    public function project(array $facts): void
    {
        $this->projects[] = $facts;
    }

    /**
     * Record a collection membership.
     *
     * @param  string  $slug  the collection's slug
     * @param  string  $alias  the member's alias in it
     * @param  string  $child  the member project's slug
     */
    public function collection(string $slug, string $alias, string $child): void
    {
        $this->collections[] = ['collection' => $slug, 'alias' => $alias, 'project' => $child];
    }

    /**
     * Something the operator has to decide about.
     *
     * 🛑 `subject` before `detail`, because the first question an operator asks
     * a migration report is "which of my things is this about".
     */
    public function finding(string $subject, string $detail): void
    {
        $this->findings[] = ['subject' => $subject, 'detail' => $detail];
    }

    /**
     * An invitation the import issued, with the one copy of its link.
     *
     * 🛑 RM-61: only the code's hash is stored (§9.1.4), so the link exists
     * here and nowhere else. An importer that dropped it issued invitations
     * nobody could ever accept. A dry run rolls the invitation back, so it
     * records the invitation with no link: a link printed from a rolled-back
     * run would lead to "no such invitation".
     *
     * @param  string  $project  the Read the Docs slug the maintainer came from
     * @param  string  $username  their Read the Docs username
     * @param  string  $email  the address the operator supplied
     * @param  string|null  $url  the acceptance link, or null in a dry run
     * @param  string|null  $expiresAt  when the link stops working, ISO 8601
     */
    public function invitation(string $project, string $username, string $email, ?string $url, ?string $expiresAt): void
    {
        $this->invitations[] = [
            'project' => $project,
            'username' => $username,
            'email' => $email,
            'url' => $this->dryRun ? null : $url,
            'expires_at' => $expiresAt,
        ];
    }

    /** @return list<array{project: string, username: string, email: string, url: string|null, expires_at: string|null}> */
    public function invitations(): array
    {
        return $this->invitations;
    }

    /** Whether there is anything the operator has to decide about. */
    public function hasFindings(): bool
    {
        return $this->findings !== [];
    }

    /** @return list<array<string, string>> */
    public function findings(): array
    {
        return $this->findings;
    }

    /** @return list<array<string, mixed>> */
    public function projects(): array
    {
        return $this->projects;
    }

    /** @return list<array<string, string>> */
    public function collections(): array
    {
        return $this->collections;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'organisation' => $this->organisation,
            'dry_run' => $this->dryRun,
            'projects' => $this->projects,
            'collections' => $this->collections,
            'invitations' => $this->invitations,
            'findings' => $this->findings,
        ];
    }
}
