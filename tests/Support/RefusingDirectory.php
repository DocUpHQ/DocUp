<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Auth\Providers\BindingContext;
use App\Auth\Providers\Ldap\LdapRefused;
use App\Auth\Providers\Ldap\LdapRejection;
use App\Auth\Providers\Ldap\ReaderDirectory;
use App\Models\ReaderIdentity;

/**
 * A directory that refuses every sign-in for one reason, and counts them.
 *
 * No directory runs in the fast tier, so the sign-in form's throttle is tested
 * against this: it must tell a wrong password from a directory that is down
 * (RM-807, B05-15).
 */
final class RefusingDirectory implements ReaderDirectory
{
    /** How many sign-ins reached the directory. */
    public int $attempts = 0;

    public function __construct(private readonly LdapRejection $rejection) {}

    /**
     * Refuse, for the reason given.
     *
     * @throws LdapRefused always
     */
    public function authenticate(BindingContext $binding, string $username, string $password): ReaderIdentity
    {
        $this->attempts++;

        throw LdapRefused::of($this->rejection);
    }
}
