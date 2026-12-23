<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\TestLogins;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\Providers\BindingContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\BindingRejection;
use App\Auth\Providers\BindingState;
use App\Models\User;
use App\Support\LocalPath;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * The test logins that have been started and not finished (§8.12.19).
 *
 * One table for every method whose test leaves DocUp and comes back: to a
 * provider (OIDC, SAML), or to a documentation address behind the edge (client
 * certificates, a trusted proxy's header). Each is found by a token that only
 * the browser it was given to holds. It ends in a recorded verification under
 * the name of the operator who started it, and never in a session.
 */
final readonly class PendingTestLogins
{
    /** Ten minutes: a sign-in at a provider, with a password manager and a second factor. */
    public const int TTL_SECONDS = 600;

    /**
     * 🛑 §8.12.19: a test login proves a binding that is waiting for one.
     *
     * @throws BindingRefused when it is not in `verifying`
     */
    public static function assertWaiting(BindingContext $binding): void
    {
        if ($binding->state !== BindingState::Verifying) {
            throw BindingRefused::of(
                BindingRejection::TransitionNotPermitted,
                'a test login proves a binding in verifying; probe it and move it there first',
            );
        }
    }

    /**
     * Record a started test login.
     *
     * @param  string  $token  what the answer will carry; stored hashed
     * @param  array<string, string|null>  $proof  the columns this method needs to check the answer
     * @param  string|null  $returnPath  a dashboard path the server chose
     * @return int when it expires, as a Unix time
     */
    public function open(BindingContext $binding, User $operator, string $token, array $proof, ?string $returnPath, ?int $now = null): int
    {
        $now ??= time();

        DB::table('binding_test_logins')->insert($proof + [
            'id' => Uuid::toBytes(Uuid::v7()),
            'organisation_id' => $binding->organisationId,
            'binding_id' => $binding->id,
            'operator_id' => $operator->id,
            'state_hash' => SecretToken::hash($token),
            'state_hash_prefix' => SecretToken::prefix($token),
            'return_path' => LocalPath::of($returnPath),
            'expires_at' => date('Y-m-d H:i:s.v', $now + self::TTL_SECONDS),
            'created_at' => date('Y-m-d H:i:s.v', $now),
            'updated_at' => date('Y-m-d H:i:s.v', $now),
        ]);

        Audit::record(
            action: 'authz.binding.test_login_started',
            actorType: ActorType::User,
            organisationId: $binding->organisationId,
            actorId: $operator->id,
            subjectType: 'auth_provider_binding',
            subjectId: $binding->id,
        );

        return $now + self::TTL_SECONDS;
    }

    /** The row a token names, finished or not, or null. */
    public function find(string $token): ?\stdClass
    {
        if ($token === '') {
            return null;
        }

        $digest = SecretToken::hash($token);

        foreach (DB::table('binding_test_logins')->where('state_hash_prefix', SecretToken::prefix($token))->get() as $candidate) {
            if (is_string($candidate->state_hash) && hash_equals($candidate->state_hash, $digest)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * 🛑 §8.12.18's single use: true for exactly one caller, and only in time.
     *
     * @param  string  $id  raw 16 bytes
     */
    public function claim(string $id, ?int $now = null): bool
    {
        $at = date('Y-m-d H:i:s.v', $now ?? time());

        return DB::table('binding_test_logins')
            ->where('id', $id)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', $at)
            ->update(['consumed_at' => $at, 'updated_at' => $at]) === 1;
    }

    /**
     * Delete test logins an hour past their expiry, spent or not.
     *
     * Each row holds the operator's id and, for OIDC, the PKCE verifier in
     * clear. Neither is any use once the exchange is over, so keeping them is
     * retention without a purpose. The reader exchanges were swept hourly and
     * this table, added later, was not (RM-782, B36-9). The hour's delay is
     * theirs: a refusal under investigation keeps the row it was judged on.
     *
     * @return int the rows deleted
     */
    public function sweep(?int $now = null): int
    {
        return DB::table('binding_test_logins')
            ->where('expires_at', '<=', date('Y-m-d H:i:s.v', ($now ?? time()) - 3600))
            ->delete();
    }
}
