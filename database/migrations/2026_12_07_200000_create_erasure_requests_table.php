<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.22.9's erasure tombstones.
 *
 * 🛑 "The erasure boundary MUST be stated honestly: DocUp erases **platform**
 * personal data and provides tombstones plus a documented rebuild/withdraw
 * procedure for data embedded in documentation **content** or git provenance,
 * which is the operator's controller responsibility."
 *
 * The tombstone is the record that erasure happened, and it is the one record
 * an erasure must leave behind. Three things make it necessary rather than
 * tidy:
 *
 * 1. **The thing erased can no longer answer for itself.** After erasure the
 *    `users` row holds no name and no address, so "was this person erased, or
 *    did they never exist?" has no answer anywhere else. A support question
 *    eighteen months later — "we asked you to delete our data in March" — is
 *    answered from here or not at all.
 *
 * 2. 🛑 **The boundary needs somewhere to be recorded.** §8.22.9 draws a line
 *    between platform data, which DocUp erases, and content or git provenance,
 *    which is the operator's responsibility as controller. A name committed
 *    into a `git log` and built into a published page is not DocUp's to remove,
 *    and an erasure that said nothing about it would imply it had been. So
 *    `content_procedure_acknowledged` records that the operator was told, and
 *    `operator_actions` lists what was left for them by name.
 *
 * 3. **It is evidence, so it is immutable by convention and insert-only in
 *    practice.** Nothing updates these rows.
 *
 * 🛑 **No name, no address, no label.** The tombstone holds the subject's
 * opaque identifier and nothing a person could be recognised from — §8.22.5's
 * rule applied to the record of erasure itself, which is the one place it
 * would be most tempting to break. A tombstone reading "erased Jane Smith"
 * would be a retained name whose entire purpose was to record that her name
 * had been removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erasure_requests', function (Blueprint $table): void {
            $table->uuidKey();

            /*
             * The subject, as an opaque identifier and a kind.
             *
             * `subject_type` is the §8.22 data subject — a dashboard user or a
             * reader identity — because the two are erased by different
             * commands and a tombstone that could not tell them apart would
             * answer the wrong question.
             */
            $table->enum('subject_type', ['user', 'reader_identity']);
            $table->uuidForeign('subject_id', false, false);

            /*
             * 🛑 Who asked, and who ran it, as identifiers only.
             *
             * `requested_by` is nullable because an erasure may be run from
             * the console by an operator with no session — and recording a
             * guess would be worse than recording nothing.
             */
            $table->uuidForeign('requested_by', true, false);
            $table->string('actor_label', 120)->nullable();

            /*
             * What was done, per table, as counts. Enough to answer "what did
             * it touch" without holding any of what it touched.
             */
            $table->json('tables_affected');
            $table->unsignedInteger('rows_deleted')->default(0);
            $table->unsignedInteger('values_overwritten')->default(0);

            /*
             * 🛑 §8.22.9's boundary, recorded rather than implied.
             *
             * `operator_actions` lists the `table.column` values erasure could
             * not reach and why — an ACME contact the certificate authority
             * also holds, for instance. An empty list is a real answer and
             * means the automatic erasure was complete.
             */
            $table->json('operator_actions');
            $table->boolean('content_procedure_acknowledged')->default(false);

            $table->datetime('erased_at', 3);
            $table->timestamps(3);

            $table->index(['subject_type', 'subject_id'], 'erasure_requests_subject');
            $table->index('erased_at', 'erasure_requests_erased_at');
        });

        DataClassification::annotate('erasure_requests', [
            ['id', 'pseudonymous', 'platform', null, 'surrogate key'],
            ['id_text', 'pseudonymous', 'platform', null, '§9.1.2 operator legibility'],
            ['subject_type', 'operational', 'platform', null, 'which §8.22 data subject this was'],
            [
                'subject_id',
                'pseudonymous',
                'platform',
                null,
                '🛑 §8.22.5: the opaque identifier of a row that holds no name after erasure. NOT personal '
                    .'data, and that is the design — a tombstone bearing a name would retain the very thing '
                    .'it records the removal of',
            ],
            ['requested_by', 'pseudonymous', 'platform', null, 'the actor, as an identifier'],
            [
                'actor_label',
                'operational',
                'platform',
                null,
                'the actor\'s ROLE at the time, never their name — "installation_owner", not "Jane Smith"',
            ],
            ['tables_affected', 'operational', 'platform', null, 'counts per table, never values'],
            ['rows_deleted', 'operational', 'platform', null, null],
            ['values_overwritten', 'operational', 'platform', null, null],
            [
                'operator_actions',
                'operational',
                'platform',
                null,
                '🛑 §8.22.9: what erasure could not reach, named so the boundary is stated rather than implied',
            ],
            [
                'content_procedure_acknowledged',
                'operational',
                'platform',
                null,
                '§8.22.9: whether the operator was shown the content/git-provenance procedure',
            ],
            ['erased_at', 'operational', 'platform', null, null],
            ['created_at', 'operational', 'platform', null, null],
            ['updated_at', 'operational', 'platform', null, null],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('erasure_requests');

        Schema::dropIfExists('erasure_requests');
    }
};
