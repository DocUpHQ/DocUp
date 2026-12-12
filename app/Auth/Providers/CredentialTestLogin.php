<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers;

use App\Auth\Providers\Oidc\OidcTestLogin;
use App\Models\User;

/**
 * 🛑 §8.12.19's human test login for the drivers a person signs in to by
 * presenting something they hold: a share link, a reader token, a password
 * (RM-2 C-01).
 *
 * > "`verifying → active` requires a passed probe **and** a human test login."
 *
 * Until Phase 42 only a test fixture could supply the second half, for every
 * driver; {@see OidcTestLogin} supplies it for OIDC
 * by a real sign-in, and this class for the credential drivers: the person
 * presents a credential issued on the binding, and it is checked by the same
 * code a reader's is — the share-link and reader-token hash, expiry,
 * revocation and use limit in {@see ReaderCredentials}, the password through
 * the password driver's own `attempt()`, throttle included. A pass records
 * who presented it; a failure records nothing and says so.
 *
 * SAML, LDAP and mTLS sign a person in through their own reader pages and are
 * refused here by name (`binding.test_login_unavailable`) rather than given a
 * test that would not be theirs.
 */
final readonly class CredentialTestLogin
{
    /** The drivers this class can test, and nothing else. */
    public const array TYPES = ['shared_link', 'reader_token', 'password'];

    /**
     * @param  Bindings  $bindings  the binding under test, and its test record
     * @param  ReaderCredentials  $credentials  checks a credential as the serving
     *                                          path would, without serving anything
     */
    public function __construct(
        private Bindings $bindings,
        private ReaderCredentials $credentials,
    ) {}

    /**
     * @param  string  $bindingId  raw 16 bytes
     * @param  string|null  $credential  the share-link or reader-token secret; unused for `password`
     * @param  string|null  $password  the link's password, or the binding's for `password`
     *
     * @throws BindingRefused `binding.test_login_unavailable` for a driver this
     *                        class does not test; `binding.transition_not_permitted` outside
     *                        `verifying`; `binding.test_login_failed` when the credential does not
     *                        satisfy the driver
     */
    public function attempt(
        string $bindingId,
        User $operator,
        ?string $credential,
        ?string $password,
        ?string $address,
    ): void {
        $binding = $this->bindings->byId($bindingId);

        if ($binding === null || ! in_array($binding->type, self::TYPES, true)) {
            throw BindingRefused::of(
                BindingRejection::TestLoginUnavailable,
                'a credential test login is for share-link, reader-token and password bindings; '
                .'an OIDC binding is tested by signing in, and SAML, LDAP and mTLS through their own pages',
            );
        }

        if ($binding->state !== BindingState::Verifying) {
            throw BindingRefused::of(
                BindingRejection::TransitionNotPermitted,
                'a test login proves a binding in verifying; probe it and move it there first',
            );
        }

        $passed = match ($binding->type) {
            'password' => DriverRegistry::require('password')->attempt(
                $binding,
                new ReaderPresentation(password: $password, remoteAddress: $address),
            )->satisfied,
            default => is_string($credential) && $credential !== ''
                && $this->credentials->presentsForTestLogin($credential, $binding->id, $password, $address),
        };

        if (! $passed) {
            throw BindingRefused::of(
                BindingRejection::TestLoginFailed,
                'the credential presented does not satisfy this binding',
            );
        }

        $this->bindings->recordTestLogin($binding->id, $operator->id);
    }
}
