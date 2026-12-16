<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source;

use App\Credentials\CredentialVault;
use App\Models\Repository;

/**
 * The one place a repository's stored credential becomes a git login (§8.3.3).
 *
 * The fetch, the branch lookup, the poll and the version sync all read the
 * repository, so all four ask here. When only the fetch did, a private
 * repository was refused before it was ever fetched (RM-286).
 */
final readonly class GitLogins
{
    /** @param  CredentialVault  $vault  opens the credential, and audits that it did */
    public function __construct(private CredentialVault $vault) {}

    /**
     * The login for a repository, or null when it is to be read anonymously.
     *
     * Null for a repository with no credential, and for a deploy key or a
     * GitHub App's key, neither of which is something git can send over HTTPS.
     *
     * 🛑 And null for a credential stored for another host. Connecting a
     * repository already refuses that pair; this is what keeps the token at
     * home if a row ever says otherwise.
     */
    public function for(Repository $repository): ?GitLogin
    {
        $credential = $repository->credential;

        if ($credential === null || $credential->provider_host !== $repository->provider_host) {
            return null;
        }

        $field = $credential->kind->tokenField();

        if ($field === null) {
            return null;
        }

        $opened = $this->vault->open($credential);
        $password = $opened[$field] ?? null;

        if ($password === null || $password->isEmpty()) {
            return null;
        }

        return new GitLogin(
            isset($opened['username']) ? $opened['username']->reveal() : $repository->provider->gitUsername(),
            $password,
        );
    }
}
