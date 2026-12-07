<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\DataProtection;

/**
 * Whose personal data a column holds.
 *
 * 🛑 Three subjects, not one, and the distinction is §8.22.9's erasure
 * boundary rather than a taxonomy. "Erase this person" has a different answer
 * for each:
 *
 * - a {@see self::User} is a dashboard account. Erasure reaches every column
 *   tied to their `users.id`, which is what `docup:erase` does.
 * - a {@see self::ReaderIdentity} is somebody who read documentation through an
 *   identity provider. They have no DocUp account and no `users` row, so a
 *   user erasure cannot reach them — their subject is the identity, erased with
 *   `docup:erase --reader`. §8.22.9 is explicit that analytics visitor hashes
 *   make reader erasure impossible by design, which is why those columns are
 *   classified `not_applicable` and the salt is destroyed instead.
 * - an {@see self::Installation} value belongs to the installation rather than
 *   to a person a request can name: an ACME contact address the operator gave
 *   a certificate authority, say. It is still personal data, and erasing it
 *   automatically would break certificate renewal — so `docup:erase` reports it
 *   for the operator rather than destroying it, which is §8.22.9's "documented
 *   procedure" rather than a silent omission.
 */
enum DataSubject: string
{
    case User = 'user';
    case ReaderIdentity = 'reader_identity';
    case Installation = 'installation';
}
