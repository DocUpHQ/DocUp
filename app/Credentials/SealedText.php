<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Credentials;

/**
 * One envelope held in a single text column (§9.1.7).
 *
 * The sealed families DocUp designed keep an envelope's four parts in four
 * columns. A column the framework owns, such as Fortify's
 * `users.two_factor_secret`, holds one string. This writes the same four parts
 * into it, so a rotation can replace the wrapped key and leave the ciphertext
 * as it was.
 */
final readonly class SealedText
{
    /**
     * What every envelope starts with. Laravel's encrypter writes base64,
     * which cannot contain a full stop, so neither is mistaken for the other.
     */
    private const string MARK = 'docup.sealed';

    /** The envelope as one string. */
    public static function pack(SealedSecret $sealed): string
    {
        return implode('.', [
            self::MARK,
            (string) $sealed->version,
            $sealed->kekFingerprint,
            base64_encode($sealed->wrappedKey),
            base64_encode($sealed->ciphertext),
        ]);
    }

    /** The envelope a string holds, or null when it holds something else. */
    public static function unpack(string $text): ?SealedSecret
    {
        if (preg_match('#^'.preg_quote(self::MARK, '#').'\.(\d+)\.([0-9a-f]{16})\.([A-Za-z0-9+/=]+)\.([A-Za-z0-9+/=]+)$#D', $text, $part) !== 1) {
            return null;
        }

        $wrapped = base64_decode($part[3], true);
        $ciphertext = base64_decode($part[4], true);

        if ($wrapped === false || $ciphertext === false) {
            return null;
        }

        return new SealedSecret((int) $part[1], $part[2], $wrapped, $ciphertext);
    }
}
