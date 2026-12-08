<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

/**
 * A key check value for the three keys §15.2 keeps out of the archive.
 *
 * 🛑 The problem this solves is a restore that appears to work. `APP_KEY` is
 * the KEK every provider secret, certificate key and ACME account key is
 * wrapped under (§9.1.7), and nothing in a database dump depends on it: the
 * rows restore, the schema restores, the dashboard loads, and the first thing
 * to notice a wrong key is a build failing to clone three weeks later, by
 * which time the correct key may be gone. §15.2 states the cost plainly —
 * "losing `APP_KEY` makes every provider secret unrecoverable" — so the restore
 * has to find out at the start.
 *
 * So `docup:backup` records `HMAC-SHA256(key, fixed context)`, truncated to 16
 * hex characters, for each of the three. This is the construction a payment HSM
 * calls a key check value, and it is safe to store beside the ciphertext for
 * the same reason: it is a one-way function of a fixed input, so it reveals
 * nothing about the key, and testing a candidate against it requires already
 * holding that candidate. 64 bits is ample for "is this the same key", which is
 * the only question being asked.
 *
 * 🛑 It is NOT an integrity check on the backup and must not be read as one.
 * It says the key in this environment is the key that sealed those rows. It
 * says nothing about whether the rows arrived intact; the manifest digests are
 * for that.
 */
final class KeyFingerprint
{
    private const string CONTEXT = 'docup.backup.key_fingerprint.v1';

    private const int LENGTH = 16;

    /** @return non-empty-string|null null when the key is not configured */
    public static function of(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        /** @var non-empty-string $fingerprint */
        $fingerprint = substr(hash_hmac('sha256', self::CONTEXT, $key), 0, self::LENGTH);

        return $fingerprint;
    }

    /**
     * The fingerprints of this environment's operator-held keys.
     *
     * `APP_PREVIOUS_KEYS` is a list and is fingerprinted element-wise, joined
     * by a comma: a previous key dropped from the list is a real change, and
     * recording only the first would hide it.
     *
     * @return array<string, string|null> keyed by environment variable
     */
    public static function current(): array
    {
        $fingerprints = [];

        foreach (BackupItem::ofKind(BackupKind::OperatorHeld) as $item) {
            $variable = $item->variable();

            if ($variable === null) {
                continue;
            }

            $fingerprints[$variable] = match ($item) {
                BackupItem::AppKey => self::of(self::string(config('app.key'))),
                BackupItem::PreviousKeys => self::list(config('app.previous_keys')),
                BackupItem::AuditKey => self::of(self::string(config('docup.audit.key'))),
                default => null,
            };
        }

        return $fingerprints;
    }

    /** @return non-empty-string|null */
    private static function list(mixed $keys): ?string
    {
        if (! is_array($keys) || $keys === []) {
            return null;
        }

        $fingerprints = [];

        foreach ($keys as $key) {
            $fingerprint = self::of(self::string($key));

            if ($fingerprint !== null) {
                $fingerprints[] = $fingerprint;
            }
        }

        if ($fingerprints === []) {
            return null;
        }

        /** @var non-empty-string $joined */
        $joined = implode(',', $fingerprints);

        return $joined;
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
