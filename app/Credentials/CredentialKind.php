<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Credentials;

/**
 * The kinds of credential a repository can be read with (§8.3.3).
 *
 * 🛑 1.0 offers one, the access token, and `SourceAccounts` stores no other.
 * The maintainer decided that on 2026-12-17 (RM-287). The other three can be
 * sealed, rotated and redacted, and nothing signs in with them. They stay
 * because the `kind` column already names them, and the GitHub App is the one
 * planned next.
 *
 * Each kind seals a different **set** of fields, which is why the payload is
 * a map rather than a single string: a GitHub App needs an app id, an
 * installation id and a PEM private key, while a PAT is one token. Sealing a
 * JSON object for all four means one cipher, one AAD and one rotation path
 * instead of four.
 */
enum CredentialKind: string
{
    /**
     * A GitHub App installation: app id, installation id and the app's RSA
     * private key, from which short-lived installation tokens are minted.
     *
     * What it would add over a token: it belongs to an organisation, so it
     * outlives the person who set it up.
     */
    case GitHubApp = 'github_app';

    /** An OAuth access token, with its refresh token and expiry. */
    case OAuth = 'oauth';

    /** A personal access token. One field, and the one most often pasted into the wrong box. */
    case PersonalAccessToken = 'pat';

    /**
     * An SSH deploy key: the private key, and the public half for the
     * operator to install at the provider.
     *
     * 🛑 The public half is **not** secret and is stored outside the sealed
     * payload, because an operator has to be able to read it to complete the
     * attachment — and a UI that must unseal a credential to show a public
     * key is a UI with an unseal path §8.3.3 does not want it to have.
     */
    case DeployKey = 'deploy_key';

    /**
     * The fields this kind seals.
     *
     * Used to validate a payload before it is sealed, so a malformed
     * credential is refused at the boundary rather than discovered when a
     * fetch fails with an unhelpful 401 months later.
     *
     * @return list<string>
     */
    public function requiredFields(): array
    {
        return match ($this) {
            self::GitHubApp => ['app_id', 'installation_id', 'private_key'],
            self::OAuth => ['access_token'],
            self::PersonalAccessToken => ['token'],
            self::DeployKey => ['private_key'],
        };
    }

    /**
     * The field holding a token a provider accepts over HTTPS, or null.
     *
     * 🛑 Null for the two kinds that are keys, so a caller can decline one
     * without opening it: an opening is audited, and one that could not have
     * been used is a row nobody can explain.
     */
    public function tokenField(): ?string
    {
        return match ($this) {
            self::PersonalAccessToken => 'token',
            self::OAuth => 'access_token',
            self::GitHubApp, self::DeployKey => null,
        };
    }

    /**
     * Fields that may be present but are not required.
     *
     * @return list<string>
     */
    public function optionalFields(): array
    {
        return match ($this) {
            self::GitHubApp => [],
            self::OAuth => ['refresh_token', 'token_type', 'scope'],
            self::PersonalAccessToken => ['username'],
            self::DeployKey => ['passphrase'],
        };
    }

    /** True when this kind authenticates over SSH rather than HTTPS. */
    public function isSsh(): bool
    {
        return $this === self::DeployKey;
    }
}
