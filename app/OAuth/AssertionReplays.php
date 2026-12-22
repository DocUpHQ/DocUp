<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Auth\Providers\Oidc\IdentityAssertionVerifier;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.24.12's "a single-use `jti`": the sole reader and writer of
 * `id_jag_replays`.
 *
 * Stricter than the draft, whose §4.4.3 lets a client present an assertion
 * again until it expires. An assertion passes through the client and is worth
 * a token to whoever holds it, so here it is worth one.
 */
final readonly class AssertionReplays
{
    /**
     * Use an assertion, once.
     *
     * Its issuer is in the key: a `jti` is unique only to whoever chose it.
     *
     * @param  int  $expires  the assertion's `exp`, unix seconds
     * @return bool false when it was used before
     */
    public function spend(string $issuer, string $jti, int $expires): bool
    {
        return DB::table('id_jag_replays')->insertOrIgnore([
            'id' => Uuid::toBytes(Uuid::v7()),
            'assertion_hash' => hash('sha256', $issuer."\0".$jti, true),
            // Past `exp` by the skew, because it is accepted for that long.
            'expires_at' => date('Y-m-d H:i:s', $expires + IdentityAssertionVerifier::LEEWAY_SECONDS + 1),
        ]) === 1;
    }

    /** Forget assertions that would now be refused as expired. */
    public function sweep(): int
    {
        return DB::table('id_jag_replays')->where('expires_at', '<=', now())->delete();
    }
}
