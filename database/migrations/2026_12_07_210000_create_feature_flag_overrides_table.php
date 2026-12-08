<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.22.10's per-scope feature-flag overrides.
 *
 * 🛑 ONE table for every flag, keyed by flag name, rather than a column per
 * flag. A column per flag makes every rollout a migration, and a migration per
 * rollout is how a flag ends up being added as a `config()` read instead —
 * which is the unregistered flag §8.22.10 exists to prevent.
 *
 * Installation scope is deliberately absent from `scope_type`. It lives in the
 * environment, where an operator with a shell sets it; a row holding it as
 * well would give one value two homes and no rule about which wins.
 * `App\Features\FeatureScope::storable()` is the same statement in code.
 *
 * 🛑 No `deleted_at`. Clearing an override DELETES the row, because the
 * meaning of "no override" is "ask the wider scope" and a soft-deleted
 * override would be a row that still answers. The audit event
 * (`feature_flag.<flag>.cleared`) is the history, which is where §8.22.10 asks
 * for it: "auditing every flip".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feature_flag_overrides', function (Blueprint $table): void {
            $table->uuidKey();

            /*
             * The flag NAME, not a foreign key: the registry is
             * configuration, so there is no table of flags to point at. A row
             * whose flag is no longer declared is unreachable rather than
             * broken — `Features` resolves through the enum, which cannot
             * name an undeclared flag.
             */
            $table->string('flag', 64);

            $table->enum('scope_type', ['organisation', 'project']);
            $table->uuidForeign('scope_id', false, false);

            $table->boolean('enabled');

            /*
             * Who set it, as an identifier and a ROLE.
             *
             * 🛑 `actor_label` is the role at the time — "org_admin" — and
             * never a name. §8.22.5 keeps names out of records that outlive the
             * account they describe, and this one does: an override survives
             * the administrator who set it.
             */
            $table->uuidForeign('set_by', true, false);
            $table->string('actor_label', 120)->nullable();

            $table->timestamps(3);

            $table->unique(['flag', 'scope_type', 'scope_id'], 'feature_flag_overrides_unique');
            $table->index(['scope_type', 'scope_id'], 'feature_flag_overrides_scope');
        });

        DataClassification::annotate('feature_flag_overrides', [
            ['id', 'pseudonymous', 'platform', null, 'surrogate key'],
            ['id_text', 'pseudonymous', 'platform', null, '§9.1.2 operator legibility'],
            ['flag', 'operational', 'platform', null, 'the §8.22.10 registry key'],
            ['scope_type', 'operational', 'platform', null, 'organisation or project'],
            ['scope_id', 'pseudonymous', 'platform', null, 'the organisation or project the override is for'],
            ['enabled', 'operational', 'platform', null, null],
            ['set_by', 'pseudonymous', 'platform', null, 'the actor, as an identifier'],
            [
                'actor_label',
                'operational',
                'platform',
                null,
                '🛑 the actor\'s ROLE at the time, never their name — §8.22.5',
            ],
            ['created_at', 'operational', 'platform', null, null],
            ['updated_at', 'operational', 'platform', null, null],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('feature_flag_overrides');

        Schema::dropIfExists('feature_flag_overrides');
    }
};
