<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.24.17's per-project AI crawler policy: for each of three kinds of AI
 * user agent, whether `robots.txt` asks it to stay away.
 *
 * > "A project administrator MUST be able to allow or refuse, separately,
 * > crawlers that collect for model training, AI search crawlers, and agents
 * > fetching on a person's request … The default is the installation's,
 * > shipped as allow, so an upgrade changes no installation's `robots.txt`."
 *
 * So every column defaults to `inherit`, and an existing project inherits the
 * installation's default, which ships as allow: nothing any crawler is asked
 * changes until somebody chooses to change it. Added at the end of the table,
 * which MySQL applies `INSTANT`.
 */
return new class extends Migration
{
    /** The three kinds, as §8.24.17 names them, and each one's column. */
    private const array COLUMNS = ['ai_training_crawlers', 'ai_search_crawlers', 'ai_user_agents'];

    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            foreach (self::COLUMNS as $column) {
                $table->enum($column, ['inherit', 'allow', 'refuse'])->default('inherit');
            }
        });

        DataClassification::annotate('projects', [
            ['ai_training_crawlers', 'operational', 'not_applicable', null, '§8.24.17: AI training crawlers; inherit, allow or refuse'],
            ['ai_search_crawlers', 'operational', 'not_applicable', null, '§8.24.17: AI search crawlers; inherit, allow or refuse'],
            ['ai_user_agents', 'operational', 'not_applicable', null, "§8.24.17: agents fetching on a person's request"],
        ]);
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn(self::COLUMNS);
        });

        DataClassification::forget('projects', self::COLUMNS);
    }
};
