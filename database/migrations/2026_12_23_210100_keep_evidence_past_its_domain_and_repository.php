<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two records outlive what they describe.
 *
 * - A hostname's ownership checks (§8.10.6, §20.3: 400 days). Releasing a
 *   hostname deleted the domain at once and cascaded to every check, so the
 *   evidence of who proved control and when was gone with one action (RM-681,
 *   B35-3). The checks now keep their host and lose only the key.
 * - A build's sources (§8.5.1). Purging a disconnected repository cascaded to
 *   the sources of builds still being served, and the ref and commit each was
 *   pinned to were lost (RM-682, B35-5). The sources now keep the repository's
 *   address and lose only the key.
 */
return new class extends Migration
{
    /**
     * Each record, its key, the table the key names, the column that keeps
     * what the key named, and where that value is read from.
     *
     * @var array<string, array{key: string, parent: string, kept: string, length: int, from: string, why: string}>
     */
    private const array RECORDS = [
        'domain_verification_events' => [
            'key' => 'domain_id', 'parent' => 'domains', 'kept' => 'host', 'length' => 253, 'from' => 'host',
            'why' => '§8.10.6: the hostname checked, kept after the domain is released (RM-681)',
        ],
        'build_sources' => [
            'key' => 'repository_id', 'parent' => 'repositories', 'kept' => 'repository_url', 'length' => 1024, 'from' => 'normalised_url',
            'why' => '§8.5.1: where the source came from, kept after the repository is purged (RM-682)',
        ],
    ];

    public function up(): void
    {
        foreach (self::RECORDS as $table => $record) {
            Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->string($record['kept'], $record['length'])->nullable()->after($record['key']));

            DB::statement(sprintf(
                'UPDATE `%s` c JOIN `%s` p ON p.`id` = c.`%s` SET c.`%s` = p.`%s`',
                $table, $record['parent'], $record['key'], $record['kept'], $record['from'],
            ));

            $this->rekey($table, $record, survivesTheParent: true);
            DataClassification::annotate($table, [[$record['kept'], 'operational', 'not_applicable', null, $record['why']]]);
        }
    }

    public function down(): void
    {
        foreach (self::RECORDS as $table => $record) {
            DataClassification::forget($table, [$record['kept']]);

            // A record whose parent is gone cannot be kept under the old key.
            DB::table($table)->whereNull($record['key'])->delete();
            $this->rekey($table, $record, survivesTheParent: false);
            Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->dropColumn($record['kept']));
        }
    }

    /**
     * Re-declare a record's key: nullable and set null, or required and cascading.
     *
     * @param  array{key: string, parent: string}  $record
     */
    private function rekey(string $table, array $record, bool $survivesTheParent): void
    {
        Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->dropForeign([$record['key']]));

        DB::statement(sprintf('ALTER TABLE `%s` MODIFY `%s` BINARY(16) %s', $table, $record['key'], $survivesTheParent ? 'NULL' : 'NOT NULL'));

        Schema::table($table, static function (Blueprint $blueprint) use ($record, $survivesTheParent): void {
            $key = $blueprint->foreign($record['key'])->references('id')->on($record['parent']);
            $survivesTheParent ? $key->nullOnDelete() : $key->cascadeOnDelete();
        });
    }
};
