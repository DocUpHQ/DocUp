<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\Ldap;

use App\Auth\Providers\BindingContext;
use App\Auth\Providers\Federation\ProvisioningRefused;
use App\Models\ReaderIdentity;

/**
 * A reader's sign-in against a directory (§8.12.18), as the sign-in form
 * needs it.
 *
 * {@see LdapAuthenticator} is the one implementation. The seam exists so a
 * test can stand a directory in that refuses for a chosen reason: the form's
 * throttle must tell a wrong password from a directory that is down, and no
 * directory runs in the fast tier to refuse either (RM-807, B05-15).
 */
interface ReaderDirectory
{
    /**
     * Authenticate a reader against the directory this binding names.
     *
     * @throws LdapRefused for a directory fault, or for credentials that do not verify
     * @throws ProvisioningRefused when the binding's provisioning mode refuses this reader
     */
    public function authenticate(BindingContext $binding, string $username, string $password): ReaderIdentity;
}
