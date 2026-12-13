<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\TwoFactor;

use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;

/**
 * Fortify's confirm action, run in one transaction with its audit event (§8.22.4).
 *
 * Fortify fires `TwoFactorAuthenticationConfirmed` after it saves the change, and only
 * when it made one. `App\Listeners\RecordAccountEvent` records the audit
 * event from it synchronously, so running the parent inside a transaction is
 * all it takes for the change and its audit row to commit together, or
 * neither. `App\Providers\FortifyServiceProvider` binds this class in place
 * of Fortify's, which Fortify's controller takes by injection.
 */
final class ConfirmTwoFactor extends ConfirmTwoFactorAuthentication
{
    /**
     * Confirm the account's two-factor enrolment with a code from its authenticator, recording it in the same transaction.
     *
     * @param  mixed  $user  the signed-in account, as Fortify's controller passes it
     * @param  string  $code  the code the authenticator shows
     *
     * @throws \Throwable whatever Fortify or the audit write throws, after the transaction rolls back
     */
    public function __invoke(mixed $user, mixed $code): void
    {
        DB::transaction(function () use ($user, $code): void {
            parent::__invoke($user, $code);
        });
    }
}
