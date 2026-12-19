<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RM-329: the organisation a person last worked in, so that signing in lands
 * on its overview rather than on a list they have to pick from again.
 *
 * On the user and not in the session, because signing out ends the session
 * and the whole point is to remember it until the next sign-in. Set to null
 * when the organisation is deleted: a remembered organisation that no longer
 * exists simply falls back to the list.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->uuidForeign('last_organisation_id', nullable: true);

            $table->foreign('last_organisation_id')
                ->references('id')->on('organisations')
                ->nullOnDelete();
        });

        DataClassification::annotate('users', [
            ['last_organisation_id', 'operational', 'platform', null, 'RM-329: where signing in lands; a preference, not a role'],
        ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['last_organisation_id']);
            $table->dropColumn('last_organisation_id');
        });

        DataClassification::forget('users', ['last_organisation_id']);
    }
};
