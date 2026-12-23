<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers;

use App\Auth\Providers\Ldap\LdapAuthenticator;
use App\Auth\Providers\Ldap\LdapRefused;
use App\Auth\Providers\TestLogins\PendingTestLogins;
use App\Models\User;
use App\Support\Uuid;

/**
 * 🛑 §8.12.19's human test login, for a method that is checked here and now
 * rather than at a provider.
 *
 * Each through the code that will decide readers: a credential issued on the
 * binding, the shared password, a username and password at the directory
 * (RM-437), an address against the ranges.
 *
 * Two have nothing to present. `portal_session` admits whoever is signed in to
 * DocUp, and the operator is; `public` admits anybody. For those the test login
 * is the operator putting their name to it, which is what §8.12.19 wants a
 * person for. So is an address: a network has nobody behind it, and the operator
 * says which address should be let in.
 */
final readonly class CredentialTestLogin
{
    /** The drivers this class can test, and nothing else. */
    public const array TYPES = ['shared_link', 'reader_token', 'password', 'ldap', 'ip_allowlist', 'portal_session', 'public'];

    /**
     * @param  Bindings  $bindings  the binding under test, and its test record
     * @param  ReaderCredentials  $credentials  checks a credential as the serving
     *                                          path would, without serving anything
     */
    public function __construct(
        private Bindings $bindings,
        private ReaderCredentials $credentials,
        private LdapAuthenticator $directory,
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
        ?string $username = null,
    ): void {
        $binding = $this->bindings->byId($bindingId);

        if ($binding === null || ! in_array($binding->type, self::TYPES, true)) {
            throw BindingRefused::of(
                BindingRejection::TestLoginUnavailable,
                'this method is tested by signing in through it, not with a credential',
            );
        }

        PendingTestLogins::assertWaiting($binding);

        $passed = match ($binding->type) {
            'password' => DriverRegistry::require('password')->attempt(
                $binding,
                new ReaderPresentation(password: $password, remoteAddress: $address),
            )->satisfied,
            'ldap' => $this->directoryAccepts($binding, $username, $password),
            'ip_allowlist', 'portal_session', 'public' => DriverRegistry::require($binding->type)->attempt(
                $binding,
                new ReaderPresentation(remoteAddress: $address, sessionSubject: 'user:'.Uuid::toText($operator->id)),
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

    /**
     * Whether the directory accepts this person, through everything a reader's
     * sign-in does up to the point where a reader would be recorded.
     *
     * @throws BindingRefused naming the directory's reason, which an operator may read and a reader may not
     */
    private function directoryAccepts(BindingContext $binding, ?string $username, ?string $password): bool
    {
        if ($username === null || $username === '' || $password === null) {
            throw BindingRefused::of(BindingRejection::TestLoginFailed, 'a directory test login needs a username and a password');
        }

        try {
            $this->directory->check($binding, $username, $password);
        } catch (LdapRefused $refused) {
            throw BindingRefused::of(BindingRejection::TestLoginFailed, 'the directory did not accept it: '.$refused->getMessage());
        }

        return true;
    }
}
