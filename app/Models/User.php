<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\HasUuidKey;
use App\Support\Uuid;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * A person who can sign in to the dashboard.
 *
 * `final` on purpose. DocUp has no single-table inheritance anywhere in the
 * data model (SPEC 10), so a subclassed model would be a surprise rather
 * than a design; behaviour that varies belongs in a concern or a service, not
 * in a subclass that silently changes what a type means.
 *
 * 🛑 The key is a raw-binary UUIDv7 via {@see HasUuidKey}, per ADR 0006. The
 * `password` cast is `hashed`, which routes through the SPEC 8.12.16 Argon2id
 * parameters in `config/hashing.php` - never Laravel's m=1024 default.
 *
 * Authentication itself is SPEC 8.13's, through Fortify.
 *
 * 🛑 **`TwoFactorAuthenticatable` is not decoration.** Without the trait the
 * whole feature is unreachable, however it is configured:
 * {@see RedirectIfTwoFactorAuthenticatable} gates the
 * challenge on `in_array(TwoFactorAuthenticatable::class,
 * class_uses_recursive($user))`, so a user who enrolled would be issued
 * a secret, shown a QR code, and then signed in with a password alone for ever.
 * A silent no-op in the authentication path, which is the class of defect
 * §9.4's level-9 namespaces exist for.
 *
 * @property-read string $id raw 16 bytes, per ADR 0006 — never the canonical form
 * @property string $name
 * @property string $email
 * @property string|null $last_organisation_id raw 16 bytes; where signing in lands (RM-329)
 * @property string|null $two_factor_secret encrypted by Fortify, never read here
 * @property string|null $two_factor_recovery_codes encrypted by Fortify
 * @property Carbon|null $two_factor_confirmed_at 🛑 §8.13.4's
 *                                                only proof of
 *                                                enrolment: a
 *                                                secret alone is
 *                                                somebody who
 *                                                abandoned the QR
 *                                                screen
 */
#[Tenancy(
    TenancyPosture::Installation,
    because: 'A person is an installation-level identity who may hold roles in several '
        .'organisations. Scoping this table by organisation would turn one human into '
        .'several accounts, each unable to see the others. Their MEMBERSHIP is org-scoped '
        .'(team_members, role_assignments); their identity is not.'
)]
#[Fillable(['name', 'email', 'password'])]
// The two-step secret and recovery codes too: serialised, a User carried
// them into whatever received it (RM-781, B34-4).
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
final class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuidKey, Notifiable, TwoFactorAuthenticatable;

    /**
     * Keep the account's audit label in `actor_labels` (§8.22.5).
     *
     * 🛑 The audit log hashes an opaque actor id, and the readable label lives
     * beside it, mutable, so that erasure can overwrite it without breaking
     * the chain. Nothing wrote a label, so the guide's "its display label is
     * replaced" described a table that was always empty (RM-794, B07-17).
     * Written on creation and on a rename; never over a tombstone, so an
     * erased account's label stays erased.
     *
     * Protected because Eloquent declares this extension point protected.
     */
    protected static function booted(): void
    {
        self::saved(static function (self $user): void {
            if (! $user->wasRecentlyCreated && ! $user->wasChanged('name')) {
                return;
            }

            $label = mb_substr((string) $user->name, 0, 255);
            $updated = DB::table('actor_labels')
                ->where('actor_id', $user->id)
                ->whereNull('tombstoned_at')
                ->update(['label' => $label, 'updated_at' => now()]);

            if ($updated === 0 && ! DB::table('actor_labels')->where('actor_id', $user->id)->exists()) {
                DB::table('actor_labels')->insert([
                    'id' => Uuid::v7(),
                    'actor_id' => $user->id,
                    'label' => $label,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    /**
     * The attributes that should be cast.
     *
     * Protected because Eloquent declares this extension point protected;
     * see the exemption and its reason in tests/Arch/PresetsTest.php.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            /*
             * 🛑 Not `encrypted`. Fortify encrypts and decrypts the two secret
             * columns itself through `Fortify::currentEncrypter()`, so a cast
             * here would encrypt an already-encrypted value on write and hand
             * the decrypter ciphertext it cannot read — breaking enrolment with
             * a `DecryptException` that names neither the cast nor the trait.
             */
            'two_factor_confirmed_at' => 'datetime',
        ];
    }
}
