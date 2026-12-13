<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Planted for RM-198: a second AUTO_INCREMENT, which the architecture test must refuse. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planted_counters', function (Blueprint $table): void {
            $table->id();
        });

        /* Classified, so the only refusal is the AUTO_INCREMENT's. */
        DataClassification::annotate('planted_counters', [
            ['id', 'operational', 'not_applicable', null, 'planted for RM-198'],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('planted_counters');
        Schema::dropIfExists('planted_counters');
    }
};
