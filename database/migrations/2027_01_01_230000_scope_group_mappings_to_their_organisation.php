<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Readers\ReaderGroups;
use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * RM-817: a group mapping is unique within its organisation.
 *
 * An installation-wide binding's reader group now names the organisation it
 * is for (§12.3's "group on this organisation"), so the same provider group
 * may map to the same reader group once per organisation. The old unique key,
 * `(binding_id, provider_group, target, target_value)`, refused the second.
 * `organisation_id` is NULL for an installation-scope role mapping, and a
 * unique index treats two NULLs as different, so the key uses a generated
 * column that reads NULL as sixteen zero bytes. 🛑 VIRTUAL, not STORED: MySQL
 * refuses a stored generated column on a column whose foreign key cascades
 * (error 1215, measured on 8.4), and `organisation_id`'s does. InnoDB indexes
 * a virtual column, unique included.
 *
 * `provider_group` keeps §9.1.6's `utf8mb4_0900_ai_ci`. RM-817 asked for a
 * binary collation, so that `Staff` and `staff` could be mapped apart;
 * §9.1.6 allows a binary collation only as `ascii_bin`, and a provider's
 * group name need not be ASCII. So two groups differing only in case still
 * cannot both be mapped on one binding.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE `provider_group_mappings` '
            .'ADD COLUMN `organisation_key` BINARY(16) AS (COALESCE(`organisation_id`, 0x00000000000000000000000000000000)) VIRTUAL AFTER `organisation_id`, '
            .'DROP INDEX `provider_group_mappings_unique`, '
            .'ADD UNIQUE INDEX `provider_group_mappings_unique` (`binding_id`, `provider_group`, `target`, `target_value`, `organisation_key`)');

        DataClassification::annotate('provider_group_mappings', [
            ['organisation_key', 'derived', 'not_applicable', null, 'RM-817: organisation_id with NULL as zero bytes, for the unique key'],
        ]);
        /*
         * Groups already on an identity, written as bare names, are qualified
         * with the organisation of the binding that wrote them, where it has
         * one. An installation-wide binding's cannot be attributed to any
         * organisation, so they stay bare and count for none (fail closed)
         * until the operator names the organisation with
         * `docup:auth:map-group --organisation` and the reader signs in again.
         */
        DB::table('reader_identities')
            ->join('auth_provider_bindings', 'auth_provider_bindings.id', '=', 'reader_identities.binding_id')
            ->whereNotNull('auth_provider_bindings.organisation_id')
            ->whereNotNull('reader_identities.reader_groups')
            ->select('reader_identities.id', 'reader_identities.reader_groups', 'auth_provider_bindings.organisation_id')
            ->orderBy('reader_identities.id')
            ->chunk(500, static function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('reader_identities')->where('id', $row->id)->update([
                        'reader_groups' => ReaderGroups::requalify((string) $row->reader_groups, (string) $row->organisation_id),
                    ]);
                }
            });
    }

    public function down(): void
    {
        DataClassification::forget('provider_group_mappings', ['organisation_key']);

        DB::statement('ALTER TABLE `provider_group_mappings` '
            .'DROP INDEX `provider_group_mappings_unique`, '
            .'DROP COLUMN `organisation_key`, '
            .'ADD UNIQUE INDEX `provider_group_mappings_unique` (`binding_id`, `provider_group`, `target`, `target_value`)');
    }
};
