<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Credentials\EnvelopeCipher;
use App\Credentials\EnvelopeEncrypter;
use App\Credentials\SealedText;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 Two-step sign-in secrets and directory entries move from Laravel's own
 * encrypter to §9.1.7's envelopes, so `docup:keys:rotate` can re-wrap them
 * (RM-291).
 *
 * This is the one time either is opened in bulk, and it happens here because
 * it cannot happen in the rotation: a rotation has no path to a plaintext.
 *
 * A value no configured key opens is left as it was. The rotation reports it
 * as stranded, which tells the operator the key that opens it is still needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $twoFactor = static fn (): string => EnvelopeCipher::twoFactorAad();

        $this->each('users', 'two_factor_secret', $twoFactor, $this->seal(serialized: true));
        $this->each('users', 'two_factor_recovery_codes', $twoFactor, $this->seal(serialized: true));
        $this->each('reader_identities', 'sealed_directory_dn', EnvelopeCipher::directoryEntryAad(...), $this->seal(serialized: false));
    }

    public function down(): void
    {
        $twoFactor = static fn (): string => EnvelopeCipher::twoFactorAad();

        $this->each('users', 'two_factor_secret', $twoFactor, $this->unseal(serialize: true));
        $this->each('users', 'two_factor_recovery_codes', $twoFactor, $this->unseal(serialize: true));
        $this->each('reader_identities', 'sealed_directory_dn', EnvelopeCipher::directoryEntryAad(...), $this->unseal(serialize: false));
    }

    /**
     * Rewrite one column, row by row, only where the value is still the one read.
     *
     * @param  Closure(string): string  $aad  from the row's id
     * @param  Closure(string, EnvelopeEncrypter): ?string  $convert  null leaves the value alone
     */
    private function each(string $table, string $column, Closure $aad, Closure $convert): void
    {
        foreach (DB::table($table)->whereNotNull($column)->select(['id', $column])->lazyById(500) as $record) {
            $row = (array) $record;

            try {
                $converted = $convert($row[$column], new EnvelopeEncrypter($aad($row['id'])));
            } catch (DecryptException) {
                continue;
            }

            if ($converted !== null) {
                DB::table($table)->where('id', $row['id'])->where($column, $row[$column])->update([$column => $converted]);
            }
        }
    }

    /** @return Closure(string, EnvelopeEncrypter): ?string */
    private function seal(bool $serialized): Closure
    {
        return static fn (string $value, EnvelopeEncrypter $envelope): ?string => SealedText::unpack($value) === null
            ? $envelope->encrypt($envelope->decrypt($value, $serialized))
            : null;
    }

    /** @return Closure(string, EnvelopeEncrypter): ?string */
    private function unseal(bool $serialize): Closure
    {
        return static fn (string $value, EnvelopeEncrypter $envelope): ?string => SealedText::unpack($value) === null
            ? null
            : Crypt::encrypt($envelope->decrypt($value), $serialize);
    }
};
