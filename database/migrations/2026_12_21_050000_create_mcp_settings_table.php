<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.24.13: "An installation owner enables MCP and anonymous access, sets the
 * origin allowlist". One row, for one installation.
 *
 * A null column means nobody has decided it here, and the operator's
 * environment (`DOCUP_MCP_*`) still does, so an upgrade changes no
 * installation's behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_settings', function (Blueprint $table): void {
            $table->uuidKey();
            // 🛑 One row: the unique index over a constant is what makes "the" setting true.
            $table->unsignedTinyInteger('singleton')->default(1);
            $table->boolean('enabled')->nullable();
            $table->boolean('anonymous')->nullable();
            $table->json('origins')->nullable();
            $table->datetime('updated_at', 3)->nullable();

            $table->unique('singleton', 'mcp_settings_singleton_unique');
        });

        DataClassification::annotate('mcp_settings', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['singleton', 'operational', 'not_applicable', null, 'always 1: the table holds one row'],
            ['enabled', 'operational', 'not_applicable', null, '§8.24.1; null leaves DOCUP_MCP_ENABLED in charge'],
            ['anonymous', 'operational', 'not_applicable', null, '§8.24.8(c); null leaves DOCUP_MCP_ANONYMOUS in charge'],
            ['origins', 'operational', 'not_applicable', null, '§8.24.2; null leaves DOCUP_MCP_ORIGINS in charge'],
            ['updated_at', 'operational', 'not_applicable', null, null],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_settings');
        DataClassification::forget('mcp_settings');
    }
};
