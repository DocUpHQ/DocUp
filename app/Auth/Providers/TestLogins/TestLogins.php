<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\TestLogins;

use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\BindingRejection;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\CredentialTestLogin;
use App\Auth\Providers\Oidc\OidcRefused;
use App\Auth\Providers\Oidc\OidcTestLogin;
use App\Auth\Providers\Saml\SamlRefused;
use App\Auth\Providers\Saml\SamlTestLogin;
use App\Models\User;

/**
 * 🛑 §8.12.19's human test login, whatever the method (RM-437).
 *
 * The dashboard, the API and `docup:auth:test-login` all start one here, so a
 * method that can be created can be tested, and so made active, from each. Three
 * callers with a list of types each is how six of them had no test at all.
 */
final readonly class TestLogins
{
    /** One collaborator for each way of signing in; {@see self::run()} picks. */
    public function __construct(
        private Bindings $bindings,
        private OidcTestLogin $oidc,
        private SamlTestLogin $saml,
        private CredentialTestLogin $credentials,
        private EdgeTestLogin $edge,
    ) {}

    /**
     * Run a test login, or start one.
     *
     * @param  string  $bindingId  raw 16 bytes
     * @param  array{credential?: string|null, username?: string|null, password?: string|null, address?: string|null}  $presented
     *                                                                                                                             for a method checked here and now
     * @param  string|null  $returnPath  a dashboard path to come back to from a provider
     * @param  string|null  $host  the documentation host, for a method tested on one
     * @return array{url: string, expires_at: int}|null where the operator finishes it, or null when it has passed
     *
     * @throws BindingRefused when it cannot be started, or what was presented does not satisfy the binding
     * @throws OidcRefused when an OpenID provider cannot be discovered
     * @throws SamlRefused when a SAML request cannot be built
     */
    public function run(string $bindingId, User $operator, array $presented, ?string $returnPath = null, ?string $host = null): ?array
    {
        $binding = $this->bindings->byId($bindingId) ?? throw BindingRefused::of(BindingRejection::UnknownDriver, 'no such binding');

        if ($binding->type === 'oidc') {
            return $this->oidc->begin($bindingId, $operator, $returnPath);
        }

        if ($binding->type === 'saml') {
            return $this->saml->begin($bindingId, $operator, $returnPath);
        }

        if (! in_array($binding->type, CredentialTestLogin::TYPES, true)) {
            return $this->edge->begin($bindingId, $operator, $host);
        }

        $this->credentials->attempt(
            bindingId: $bindingId,
            operator: $operator,
            credential: $presented['credential'] ?? null,
            password: $presented['password'] ?? null,
            address: $presented['address'] ?? null,
            username: $presented['username'] ?? null,
        );

        return null;
    }
}
