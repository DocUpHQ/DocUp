<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\DataProtection;

use App\Auth\OrganisationContext;
use App\Support\EmailAddress;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * Resolves "who" for `docup:dsar:export` and `docup:erase`.
 *
 * 🛑 Separate from both commands, so the two cannot disagree about who a name
 * means. An export that answered for one person and an erasure that erased
 * another would be the worst failure in this namespace, and it is the kind that
 * arrives from two plausible lookups written a week apart.
 *
 * 🛑 **A row with `deleted_at` set is found.** `users` has the column, but
 * the model does not soft-delete and nothing in the application sets it, so
 * today no account is in such a state (RM-794, B07-17: this described a
 * dashboard deletion and recovery window that do not exist). The lookup
 * still ignores the column, because a row that holds personal data must be
 * found by "export what you hold about me" and reached by "erase me" however
 * it came to be marked — answering "we hold nothing" about it is the failure
 * §8.22.6 describes.
 */
final class SubjectLookup
{
    /** @param  OrganisationContext  $context  reads across organisations */
    public function __construct(private readonly OrganisationContext $context) {}

    /**
     * Find a subject by email address or canonical UUID.
     *
     * An address that was invited and never made an account is found too
     * (RM-523), with `invited_only` set and a key that names no row, so the
     * register's rules by address reach its invitations and its rules by key
     * touch nothing. Such a subject cannot be queued, because the job looks
     * its subject up again by that key.
     *
     * @return array{id: string, email: string|null, invited_only?: bool}|null the raw 16-byte key, and the
     *                                                                         address where the subject has one
     */
    public function find(DataSubject $subject, string $needle): ?array
    {
        /** @var array{id: string, email: string|null, invited_only?: bool}|null $found */
        $found = $this->context->acrossAllOrganisations(
            fn (): ?array => match ($subject) {
                DataSubject::User => $this->user($needle),
                DataSubject::ReaderIdentity => $this->reader($needle),
                DataSubject::Installation => null,
            },
        );

        return $found;
    }

    /**
     * A dashboard account, by address or key, soft-deleted included; or an
     * address that only invitations hold.
     *
     * @return array{id: string, email: string|null, invited_only?: bool}|null
     */
    private function user(string $needle): ?array
    {
        $bytes = Uuid::tryToBytes($needle);

        $row = $bytes === null
            ? DB::table('users')->where('email', $needle)->first(['id', 'email'])
            : DB::table('users')->where('id', $bytes)->first(['id', 'email']);

        /*
         * 🛑 The collation matched an address that differs by an accent, so
         * erasing josé@ erased jose@ (RM-781, B35-9). What SQL found is
         * someone else unless PHP agrees.
         */
        if ($row !== null && $bytes === null && ! EmailAddress::same($needle, (string) ($row->email ?? ''))) {
            $row = null;
        }

        $invited = $bytes === null && DB::table('invitations')->where('email', $needle)->pluck('email')
            ->contains(static fn (mixed $email): bool => is_string($email) && EmailAddress::same($needle, $email));

        if ($row === null && $invited) {
            return ['id' => Uuid::v7(), 'email' => $needle, 'invited_only' => true];
        }

        if ($row === null) {
            return null;
        }

        /** @var object{id: string, email: string} $row */
        return ['id' => $row->id, 'email' => $row->email];
    }

    /**
     * A reader identity, by key only.
     *
     * 🛑 There is no address to look one up by, and that is §8.12's design
     * rather than an omission: a reader identity holds a `subject_hash` from
     * the operator's identity provider, never the subject itself. Accepting an
     * email here would mean either storing one or hashing a guess with the
     * wrong binding's parameters — so the caller gives the identity's id, which
     * is what the dashboard shows them.
     *
     * @return array{id: string, email: string|null}|null
     */
    private function reader(string $needle): ?array
    {
        $bytes = Uuid::tryToBytes($needle);

        if ($bytes === null) {
            return null;
        }

        $row = DB::table('reader_identities')->where('id', $bytes)->first(['id']);

        if ($row === null) {
            return null;
        }

        /** @var object{id: string} $row */
        return ['id' => $row->id, 'email' => null];
    }
}
