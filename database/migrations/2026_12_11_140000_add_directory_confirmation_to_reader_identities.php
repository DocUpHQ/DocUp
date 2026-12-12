<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Auth\Providers\Ldap\DirectoryGroups;
use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 🛑 C-15: what DocUp needs to ask an LDAP directory about a reader again,
 * without the reader.
 *
 * §8.13.7 reconciles a reader's groups at sign-in, and for LDAP nothing else
 * ever did — so a group removed in the directory stayed on a live session until
 * it expired. Re-reading the directory needs two facts the table did not hold:
 *
 * - **which entry** the reader is, because `subject_hash` is a keyed digest
 *   and a directory cannot be searched by one. Stored as the entry's DN,
 *   **sealed** with `APP_KEY`, so a copy of this table without the key still
 *   cannot say who reads what — the property §8.12.1's keyed digest exists
 *   for, and one a readable `uid=…` beside it would give away;
 * - **when** the directory last confirmed the groups, which is what lets
 *   {@see DirectoryGroups} re-read them on time and stop counting them when
 *   nothing has confirmed them for too long.
 *
 * Both nullable, and null is meaningful rather than missing: groups a provider
 * asserted at a sign-in (OIDC, SAML) have no directory to re-read and carry no
 * confirmation, and keep exactly the behaviour they had. An LDAP identity from
 * before this migration is in the same position until its next sign-in, which
 * records both. No backfill, because there is nothing true to backfill with.
 *
 * NOT indexed: both are read by the identity's primary key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reader_identities', function (Blueprint $table): void {
            /* A sealed payload is several times the DN it seals, and a DN has no fixed bound. */
            $table->text('sealed_directory_dn')->nullable()->after('reader_groups');
            $table->datetime('directory_checked_at', 3)->nullable()->after('sealed_directory_dn');
        });

        DataClassification::annotate('reader_identities', [
            /*
             * 🛑 `personal`, although sealed: the person it names is recoverable
             * with the key, so it is erased with the reader (§8.22.7), and an
             * erased entry simply stops the re-read — the groups then lapse
             * until the reader next signs in.
             */
            ['sealed_directory_dn', 'personal', 'platform', null, '🛑 C-15: the LDAP entry DN, sealed with APP_KEY; read only to re-read groups'],
            /*
             * `operational`, and deliberately not erased with the reader: it is
             * the control that makes unconfirmed groups lapse, and an erasure
             * that nulled it would turn a directory-backed identity back into one
             * whose groups never age — an erasure that widened access.
             */
            ['directory_checked_at', 'operational', 'not_applicable', null, '🛑 C-15: when a directory last confirmed reader_groups; they lapse without it'],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('reader_identities', ['sealed_directory_dn', 'directory_checked_at']);

        Schema::table('reader_identities', function (Blueprint $table): void {
            $table->dropColumn(['sealed_directory_dn', 'directory_checked_at']);
        });
    }
};
