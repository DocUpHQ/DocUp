<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

use App\Models\User;

/**
 * What an operator asked `docup:import:rtd` to do.
 *
 * 🛑 **`dryRun` defaults to true and the command's flag is `--commit`**, not
 * the other way round. A migration is irreversible in the way that matters —
 * it is run against a tenant, under a deadline, by somebody who has not read
 * the report yet — and a default that writes is a default that writes before
 * anybody has looked. The inversion is the device this build keeps reaching
 * for: make forgetting produce the safe outcome rather than the silent one.
 */
final readonly class ImportOptions
{
    /**
     * @param  bool  $dryRun  plan and report, write nothing
     * @param  array<string, string>  $maintainerEmails  Read the Docs username → address.
     *                                                   §8.21.1 asks for "maintainers →
     *                                                   invitations" and the API exposes
     *                                                   only `{"username": "..."}`, so the
     *                                                   addresses can only come from the
     *                                                   operator; see the class comment on
     *                                                   {@see RtdProject}.
     * @param  User|null  $invitedBy  who the invitation is from. Null means no
     *                                invitations are issued at all, because
     *                                §8.2's invitation carries an inviter and
     *                                inventing one would put a name in an
     *                                email nobody sent.
     * @param  list<string>  $extraDomains  hosts the operator knows about that
     *                                      `urls.documentation` cannot reveal —
     *                                      Read the Docs publishes no domains
     *                                      endpoint, so a second custom domain
     *                                      is invisible to the API
     * @param  array<string, string>  $slugOverrides  Read the Docs slug → DocUp slug.
     *                                                🛑 Not a convenience. A Read the Docs
     *                                                slug may contain a dot and run to 100
     *                                                characters, while a DocUp project slug
     *                                                is §8.2.6's alias grammar — 64
     *                                                characters, no dots — so some projects
     *                                                simply cannot keep their slug. Without
     *                                                this the importer could only report the
     *                                                refusal, which makes the one command
     *                                                whose job is to get a team across a dead
     *                                                end for the teams that most need it.
     * @param  string|null  $actorId  raw 16 bytes, for the audit trail
     */
    public function __construct(
        public bool $dryRun = true,
        public array $maintainerEmails = [],
        public ?User $invitedBy = null,
        public bool $includeSubprojects = true,
        public bool $includeTranslations = true,
        public array $extraDomains = [],
        public array $slugOverrides = [],
        public ?string $actorId = null,
    ) {}

    /** The DocUp slug this Read the Docs slug should become. */
    public function slugFor(string $rtdSlug): string
    {
        return $this->slugOverrides[mb_strtolower($rtdSlug)] ?? $this->slugOverrides[$rtdSlug] ?? $rtdSlug;
    }

    /** The address for a Read the Docs username, where the operator gave one. */
    public function emailFor(string $username): ?string
    {
        return $this->maintainerEmails[mb_strtolower($username)]
            ?? $this->maintainerEmails[$username]
            ?? null;
    }
}
