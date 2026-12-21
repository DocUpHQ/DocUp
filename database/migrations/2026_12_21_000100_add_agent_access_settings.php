<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.24.1's organisation and project levels of agent access (§10.10).
 *
 * > "**Organisation:** an administrator chooses `off` (default), `opt_in`
 * > (projects hidden until exposed) or `opt_out` (projects exposed until
 * > hidden). **Project:** `inherit`, `exposed` or `hidden`. Exposure only
 * > narrows (§8.12.8)."
 *
 * 🛑 Both default to the closed answer: an organisation is `off` and a project
 * inherits it, so an upgrade exposes nothing to any agent. Added at the end of
 * their tables, which MySQL applies `INSTANT`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table): void {
            $table->enum('agent_access', ['off', 'opt_in', 'opt_out'])->default('off');
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->enum('agent_exposure', ['inherit', 'exposed', 'hidden'])->default('inherit');
        });

        DataClassification::annotate('organisations', [
            ['agent_access', 'operational', 'not_applicable', null, '§8.24.1: off, opt_in or opt_out; off by default'],
        ]);

        DataClassification::annotate('projects', [
            ['agent_exposure', 'operational', 'not_applicable', null, '§8.24.1: inherit, exposed or hidden; only narrows'],
        ]);
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table): void {
            $table->dropColumn('agent_access');
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('agent_exposure');
        });

        DataClassification::forget('organisations', ['agent_access']);
        DataClassification::forget('projects', ['agent_exposure']);
    }
};
