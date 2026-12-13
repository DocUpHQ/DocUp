<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\TwoFactor;

use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;

/**
 * Fortify's enable action, run in one transaction with its audit event (§8.22.4).
 *
 * Fortify fires `TwoFactorAuthenticationEnabled` after it saves the change, and only
 * when it made one. `App\Listeners\RecordAccountEvent` records the audit
 * event from it synchronously, so running the parent inside a transaction is
 * all it takes for the change and its audit row to commit together, or
 * neither. `App\Providers\FortifyServiceProvider` binds this class in place
 * of Fortify's, which Fortify's controller takes by injection.
 */
final class EnableTwoFactor extends EnableTwoFactorAuthentication
{
    /**
     * Enable two-factor authentication for the account, recording it in the same transaction.
     *
     * @param  mixed  $user  the signed-in account, as Fortify's controller passes it
     * @param  bool  $force  true to replace a secret that already exists
     *
     * @throws \Throwable whatever Fortify or the audit write throws, after the transaction rolls back
     */
    public function __invoke(mixed $user, mixed $force = false): void
    {
        DB::transaction(function () use ($user, $force): void {
            parent::__invoke($user, $force);
        });
    }
}
