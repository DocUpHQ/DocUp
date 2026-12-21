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
 * §8.24.14's usage rollups, §8.24.15's per-organisation limits, and the
 * source of a search (§8.17.5).
 *
 * - `agent_usage_hourly` counts what agents did: one row an hour for each
 *   organisation, principal, client, tool and project. 🛑 It holds no query,
 *   no page and no argument (§20.3).
 * - `organisation_limits` is the operator's exception to a limiter's default
 *   for one organisation.
 * - `search_queries.source` keeps what agents searched for apart from what
 *   readers did. It joins the unique key, so one can never add to the other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_usage_hourly', function (Blueprint $table): void {
            $table->uuidKey();
            $table->binary('organisation_id', 16, true);
            $table->datetime('hour');
            $table->enum('principal_kind', ['user', 'reader_identity', 'grant', 'reader_token', 'anonymous']);
            $table->binary('principal_id', 16, true)->nullable();
            $table->string('client', 2048)->nullable();
            $table->binary('client_hash', 32, true)->nullable()->storedAs('UNHEX(SHA2(client, 256))');
            $table->binary('project_id', 16, true)->nullable();
            $table->string('tool', 32);

            /*
             * The dimensions above as one hash, for the unique key an atomic
             * upsert needs: three of them are nullable, and MySQL lets a
             * unique index hold any number of rows with a null in it.
             * Computed by App\Mcp\AgentUsage and not generated, because MySQL
             * refuses ON DELETE CASCADE on a stored generated column's base.
             */
            $table->binary('dimension_hash', 32, true);

            $table->unsignedInteger('calls')->default(0);
            $table->unsignedBigInteger('results')->default(0);
            $table->unsignedBigInteger('bytes')->default(0);
            $table->unsignedInteger('refusals')->default(0);
            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->unique(['hour', 'organisation_id', 'dimension_hash'], 'agent_usage_rollup_unique');
            $table->index(['organisation_id', 'hour'], 'agent_usage_tenant_index');
            $table->index('principal_id', 'agent_usage_principal_index');
        });

        DataClassification::annotate('agent_usage_hourly', [
            ['id', 'operational', 'not_applicable', 'agent_usage_hourly', null],
            ['id_text', 'derived', 'not_applicable', 'agent_usage_hourly', 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', 'agent_usage_hourly', "§8.24.14's rollup grain"],
            ['hour', 'personal', 'platform', 'agent_usage_hourly', "§8.24.14: when a person's agent read, to the hour"],
            ['principal_kind', 'operational', 'not_applicable', 'agent_usage_hourly', "§8.24.8's kinds, and how a grant signed in"],
            ['principal_id', 'pseudonymous', 'platform', 'agent_usage_hourly', 'the user, reader identity, grant or token; null for an anonymous agent'],
            ['client', 'operational', 'not_applicable', 'agent_usage_hourly', "the application's client_id, often an https URL"],
            ['client_hash', 'derived', 'not_applicable', 'agent_usage_hourly', '§9.1.5 companion hash'],
            ['project_id', 'operational', 'not_applicable', 'agent_usage_hourly', 'null when a call covered several projects, or none'],
            ['tool', 'operational', 'not_applicable', 'agent_usage_hourly', "one of DocUp's own tool names"],
            ['dimension_hash', 'derived', 'not_applicable', 'agent_usage_hourly', 'the rollup key, over the columns above'],
            ['calls', 'derived', 'not_applicable', 'agent_usage_hourly', 'rollup counter'],
            ['results', 'derived', 'not_applicable', 'agent_usage_hourly', 'rollup counter'],
            ['bytes', 'derived', 'not_applicable', 'agent_usage_hourly', 'rollup counter'],
            ['refusals', 'derived', 'not_applicable', 'agent_usage_hourly', 'rollup counter'],
            ['created_at', 'operational', 'not_applicable', 'agent_usage_hourly', null],
            ['updated_at', 'operational', 'not_applicable', 'agent_usage_hourly', null],
        ]);

        Schema::create('organisation_limits', function (Blueprint $table): void {
            $table->uuidKey();
            $table->binary('organisation_id', 16, true);
            $table->string('limiter', 32);
            $table->unsignedInteger('per_minute');
            $table->datetime('updated_at', 3)->nullable();

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->unique(['organisation_id', 'limiter'], 'organisation_limits_unique');
        });

        DataClassification::annotate('organisation_limits', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', null, null],
            ['limiter', 'operational', 'not_applicable', null, "§9.3.5: a limiter's name in the registry"],
            ['per_minute', 'operational', 'not_applicable', null, "§8.24.15: this organisation's limit"],
            ['updated_at', 'operational', 'not_applicable', null, null],
        ]);

        Schema::table('search_queries', function (Blueprint $table): void {
            $table->enum('source', ['reader', 'agent'])->default('reader');
            $table->dropUnique('search_queries_rollup_unique');
            $table->unique(['day', 'project_id', 'query_hash', 'visitor_hash', 'source'], 'search_queries_rollup_unique');
        });

        DataClassification::annotate('search_queries', [
            ['source', 'operational', 'not_applicable', 'search_queries', '§8.24.14: a reader searched, or an AI agent did'],
        ]);
    }

    public function down(): void
    {
        // The older key cannot tell an agent's row from a reader's.
        DB::table('search_queries')->where('source', 'agent')->delete();

        Schema::table('search_queries', function (Blueprint $table): void {
            $table->dropUnique('search_queries_rollup_unique');
            $table->dropColumn('source');
            $table->unique(['day', 'project_id', 'query_hash', 'visitor_hash'], 'search_queries_rollup_unique');
        });

        DB::table('data_class_annotations')->where('table_name', 'search_queries')->where('column_name', 'source')->delete();

        Schema::dropIfExists('organisation_limits');
        DataClassification::forget('organisation_limits');
        Schema::dropIfExists('agent_usage_hourly');
        DataClassification::forget('agent_usage_hourly');
    }
};
