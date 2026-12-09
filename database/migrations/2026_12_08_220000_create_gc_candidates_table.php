<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §10.3's `gc_candidates`, and §8.8.9's reason for needing a table at all.
 *
 * > §8.8.9: "Garbage collection MUST be **two-phase** mark-and-sweep against
 * > live pointers and pins, only for terminal builds older than 24 hours, and
 * > MUST move swept objects to a quarantine prefix with a 14-day grace before
 * > permanent deletion."
 *
 * 🛑 **Why two phases, and why the table is the mechanism.** A single pass
 * cannot be safe without a global lock. Liveness is a property of pointers
 * that move: §8.8.4's publish is a compare-and-swap on `published_manifest_id`
 * and §8.8.5's rollback flips it backwards, so a build that is unreferenced at
 * the instant the collector looks may be the published build a moment later.
 * Two phases replace the lock with time: a build must be observed unreferenced
 * **twice, at two separate times**, and this table is where the first
 * observation is remembered between the two. A candidate that has become live
 * in the interval is dropped rather than swept.
 *
 * 🛑 **One row per build, and the row is deleted when the objects are.** The
 * permanent record of a deletion is the §8.22.1 audit event, which outlives
 * the data it describes by design. Keeping a `deleted` row here as well would
 * be a second register of the same fact with no retention class of its own —
 * and §20.3's table is the one place a retention period may be declared.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gc_candidates', function (Blueprint $table): void {
            $table->uuidKey();
            $table->uuidForeign('organisation_id');

            /*
             * 🛑 UNIQUE. The mark phase is idempotent and runs nightly: a
             * second mark of the same build must refresh the row it already
             * has, not add an observation beside it. Without this, a build
             * marked thirty nights running would be swept thirty times and
             * `swept_at` would mean nothing.
             *
             * `cascadeOnDelete` because the candidacy has no meaning without
             * the build: a purged version takes its builds with it (§8.22.6),
             * and `docup:purge` discards those bytes directly.
             */
            $table->uuidForeign('build_id', index: false);
            $table->unique('build_id', 'gc_candidates_build_unique');

            /*
             * `marked`: observed unreferenced once. Not yet touched.
             * `quarantined`: moved to `quarantine/<sweep_id>/`, inside its grace.
             *
             * No `deleted` case: the row goes when the objects do. See the
             * class docblock.
             */
            $table->enum('state', ['marked', 'quarantined'])->default('marked');

            $table->datetime('marked_at', 3);
            $table->datetime('swept_at', 3)->nullable();

            /*
             * The deadline, stored rather than computed from `swept_at` plus
             * the configured grace.
             *
             * 🛑 Deliberate, and the reverse of how the rest of §20.3 works.
             * Every other class compares a timestamp against `now()` minus the
             * current setting, so lowering the setting shortens the window for
             * rows already written. Here that would destroy objects an operator
             * was still inside the grace for: the grace is a promise made at
             * the moment of the sweep, and `DOCUP_QUARANTINE_GRACE_DAYS` can be
             * lowered by someone who has no idea what is currently in
             * quarantine. Stored, the promise survives the setting.
             */
            $table->datetime('grace_until', 3)->nullable();

            /*
             * The sweep that moved it, which is also the quarantine prefix's
             * own path segment (§10.3: `quarantine/<sweep_id>/...`). One sweep
             * run shares one id, so an operator restoring from quarantine
             * restores a run rather than hunting per build.
             */
            $table->uuidForeign('sweep_id', nullable: true, index: false);

            // What it cost, recorded at sweep time. Afterwards the objects are
            // in quarantine and the answer would need a second walk of the store.
            $table->unsignedBigInteger('bytes')->nullable();

            /*
             * Why it was marked, as a stable identifier rather than prose.
             * An operator asking "why is this build about to go" gets
             * `beyond_retained_copies` or `version_unpublished`, which they
             * can grep for and which the API could publish.
             */
            $table->string('reason', 96);

            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();

            // The sweep reads `state` + `marked_at`; the expiry reads
            // `state` + `grace_until`. Two phases, two access paths.
            $table->index(['state', 'marked_at'], 'gc_candidates_state_marked_index');
            $table->index(['state', 'grace_until'], 'gc_candidates_state_grace_index');
            $table->index(['organisation_id', 'state'], 'gc_candidates_org_state_index');

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('build_id')->references('id')->on('builds')->cascadeOnDelete();
        });

        DataClassification::annotate('gc_candidates', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', null, 'tenancy key (§8.2.1)'],
            ['build_id', 'operational', 'not_applicable', null, '§8.8.9 the build whose objects are candidates'],
            ['state', 'operational', 'not_applicable', null, '🛑 §8.8.9 two-phase: marked, then quarantined'],
            ['marked_at', 'operational', 'not_applicable', null, 'the first observation of unreferencedness'],
            ['swept_at', 'operational', 'not_applicable', null, 'the second observation, and the move'],
            ['grace_until', 'operational', 'not_applicable', null, '🛑 §20.3 quarantined_objects; stored so lowering the setting cannot shorten a promise already made'],
            ['sweep_id', 'operational', 'not_applicable', null, '§10.3 quarantine/<sweep_id>/'],
            ['bytes', 'operational', 'not_applicable', null, 'what the sweep reclaimed'],
            ['reason', 'operational', 'not_applicable', null, 'a stable identifier, never free text'],
            ['created_at', 'operational', 'not_applicable', null, null],
            ['updated_at', 'operational', 'not_applicable', null, null],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('gc_candidates');

        DataClassification::forget('gc_candidates', [
            'id', 'id_text', 'organisation_id', 'build_id', 'state', 'marked_at',
            'swept_at', 'grace_until', 'sweep_id', 'bytes', 'reason',
            'created_at', 'updated_at',
        ]);
    }
};
