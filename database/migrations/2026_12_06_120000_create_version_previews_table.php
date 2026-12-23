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
 * §8.20's pull-request previews.
 *
 * 🛑 A preview is a **project version**, not a parallel concept (§8.20.1: "an
 * ephemeral project version cloning the base version's mounts"). That is the
 * load-bearing decision in this migration, and the alternative was a separate
 * `previews` table holding its own mounts: it was rejected because every
 * serving guarantee this product has — the resolver, `EffectiveAccess`, the
 * manifest pointer, the artifact tree — is written against a project version.
 * A preview that were anything else would need each of those re-implemented
 * for it, and the re-implementation is where a preview starts serving private
 * content anonymously.
 *
 * So `project_versions.kind` gains a third value and the pull-request linkage
 * lives beside it, in its own table.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * 🛑 Appended, never reordered.
         *
         * MySQL rewrites an `ENUM` column in place only when the new
         * definition is a superset whose existing members keep their ordinal
         * positions and the storage width does not change. Three members
         * still fit in one byte, and `preview` goes last — so this is an
         * in-place metadata change rather than a rebuild of a table that
         * §10.9 lists as hot.
         *
         * Inserting `preview` between the existing two would renumber
         * `release` and silently reinterpret every stored row.
         */
        DB::statement(
            "ALTER TABLE project_versions
             MODIFY COLUMN kind ENUM('channel', 'release', 'preview') NOT NULL"
        );

        Schema::create('version_previews', function (Blueprint $table): void {
            /*
             * 🛑 The macros, not `binary(..., 16)` on its own. §9.1.1 asks
             * for `BINARY(16)`, and Laravel's two-argument `binary()` emits
             * `VARBINARY(16)` — which stores the same bytes, indexes a
             * length prefix instead of a fixed key, and is what
             * `SchemaConformanceTest` exists to catch. It caught this.
             */
            $table->uuidKey();

            $table->uuidForeign('organisation_id');
            $table->uuidForeign('project_id');

            /*
             * The ephemeral version this preview is.
             *
             * 🛑 Cascading delete, and the direction matters: the version is
             * the thing that serves, so the version's removal must take this
             * row with it. The reverse — deleting this row leaving an
             * orphaned servable version — is §8.20.4's expiry failing open,
             * which means a closed pull request's documentation stays up.
             */
            $table->uuidForeign('project_version_id', index: false);
            $table->unique('project_version_id');

            /*
             * The version whose mounts were cloned. Kept because §8.20.1's
             * "re-pinning **only** the affected mount" is only checkable
             * against the base, and because a preview comment that cannot say
             * what it is a preview *of* is not much use to a reviewer.
             */
            $table->uuidForeign('base_version_id');

            /*
             * Which integration delivered the pull request, and the mount the
             * pull request belongs to. `component_mount_id` is the "affected
             * mount" of §8.20.1 — the one re-pinned to the head commit while
             * every other mount keeps the base's selector.
             */
            $table->uuidForeign('integration_id', nullable: true);
            $table->uuidForeign('component_mount_id', nullable: true);

            /*
             * Provider coordinates. `repository_full_name` is the provider's
             * own `owner/name`, stored as it was received rather than parsed,
             * because five providers spell it five ways and the only use for
             * it is addressing the provider again.
             */
            $table->string('provider', 32);
            $table->string('repository_full_name', 255);
            $table->unsignedInteger('number');

            $table->string('head_ref', 255);

            /*
             * 🛑 `varchar(40)`, not `char(40)`, because one of the five
             * providers does not send a full object id.
             *
             * Measured against the published payload documentation on
             * 2026-12-04: Bitbucket Cloud's `repo:push` hashes are 40 hex
             * characters, and its `pullrequest:*` hashes — `source.commit
             * .hash`, `destination.commit.hash`, `merge_commit.hash` — are
             * **12**, consistently, on the same documentation page. The
             * abbreviation is not a defect to repair here: Bitbucket's own
             * build-status endpoint is keyed by exactly that string, so
             * §8.20.5 posts the check against what arrived.
             *
             * A `char(40)` would have accepted it, space-padded it and
             * returned it trimmed, so nothing would have failed — the column
             * would simply have been documenting a guarantee it was not
             * keeping. What this column holds is the head commit **as the
             * provider identified it**, and the type now says so.
             */
            $table->string('head_sha', 40);

            /*
             * 🛑 §8.20.2's switch, decided once at admission and stored.
             *
             * Not recomputed at build time, deliberately. A preview build
             * asks "may I have credentials?" and the answer must not depend
             * on re-reading a provider payload that has since been edited —
             * a pull request can be retargeted from a fork to a branch and
             * back, and a build that re-derived this would hand a fork's
             * head commit the repository's deploy key.
             */
            $table->boolean('from_fork');

            $table->enum('state', ['open', 'closed'])->default('open');
            $table->dateTime('closed_at', 3)->nullable();

            /*
             * 🛑 §8.20.4: "artifacts deleted 7 days later". Stored as the
             * moment rather than computed from `closed_at` at purge time, so
             * that changing the retention default cannot retroactively delete
             * artifacts an operator still expected to have.
             */
            $table->dateTime('artifacts_purge_after', 3)->nullable();
            $table->dateTime('artifacts_purged_at', 3)->nullable();

            /*
             * The provider's identifier for the comment we posted, so an
             * update edits it instead of adding another. §8.20.5 asks for the
             * URL to be posted; a reviewer who pushes eleven times and finds
             * eleven comments would reasonably call that a defect.
             *
             * 🛑 `_ref`, not `_id`. It is the provider's own string — a
             * GitHub comment id, a GitLab note id — and §9.1.1 reserves the
             * `_id` suffix for this installation's `BINARY(16)` UUIDv7 keys.
             * `SchemaConformanceTest` enforces that by name, correctly: a
             * column called `..._id` that is not one is exactly the sort of
             * thing a reader of the schema would mis-join.
             */
            $table->string('comment_external_ref', 128)->nullable();

            $table->dateTime('created_at', 3)->nullable();
            $table->dateTime('updated_at', 3)->nullable();

            /*
             * 🛑 One preview per pull request per project, which is what makes
             * a re-delivered `synchronize` event an update rather than a
             * second preview. Without this the fan-out cap in §8.20.3 would
             * be counting rows a redelivery had already doubled.
             */
            $table->unique(['project_id', 'provider', 'repository_full_name', 'number'], 'version_previews_pr_unique');

            /* The purge sweep's access path: open previews are skipped. */
            $table->index(['state', 'artifacts_purge_after'], 'version_previews_purge_index');

            /*
             * 🛑 The constraints the comments above promise, which were
             * **absent** — `uuidForeign()` declares a `BINARY(16)` column and
             * an index, and nothing else. Every cascade documented in this
             * migration was therefore a comment describing behaviour the
             * schema did not have.
             *
             * What that cost: `docup:purge`'s hard delete of a project
             * removes its versions and would have left `version_previews`
             * rows behind holding a provider's repository name, branch name
             * and pull-request number — pseudonymous data surviving an
             * erasure that §8.22 says removes it, with no owning project to
             * find it by. A soft delete is unaffected either way.
             *
             * `base_version_id` cascades too: a preview whose base has been
             * deleted has nothing to clone from and no meaning. `integration_id`
             * and `component_mount_id` are nullable and nulled instead, because
             * a preview outliving the integration that delivered it is a
             * preview that can still be torn down — and losing the row would
             * be §8.20.4 failing open, which is the direction that leaves a
             * closed pull request's documentation up.
             */
            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->foreign('project_version_id')->references('id')->on('project_versions')->cascadeOnDelete();
            $table->foreign('base_version_id')->references('id')->on('project_versions')->cascadeOnDelete();
            $table->foreign('integration_id')->references('id')->on('webhook_integrations')->nullOnDelete();
            $table->foreign('component_mount_id')->references('id')->on('component_mounts')->nullOnDelete();
        });

        DataClassification::annotate('version_previews', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', 'preview', null],
            ['project_id', 'operational', 'not_applicable', 'preview', null],
            ['project_version_id', 'operational', 'not_applicable', 'preview', "§8.20.1's ephemeral version"],
            ['base_version_id', 'operational', 'not_applicable', 'preview', 'the version whose mounts were cloned'],
            ['integration_id', 'operational', 'not_applicable', 'preview', 'which integration delivered the pull request'],
            ['component_mount_id', 'operational', 'not_applicable', 'preview', "🛑 §8.20.1's affected mount — the only one re-pinned"],
            ['provider', 'operational', 'not_applicable', 'preview', null],
            ['repository_full_name', 'content', 'content', 'preview', "the provider's own owner/name, stored unparsed"],
            ['number', 'operational', 'not_applicable', 'preview', 'pull request number at the provider'],
            ['head_ref', 'content', 'content', 'preview', 'branch name, which can carry a ticket id or a customer name'],
            ['head_sha', 'operational', 'not_applicable', 'preview', 'the head commit as the provider identified it; abbreviated on Bitbucket Cloud'],
            ['from_fork', 'operational', 'not_applicable', 'preview', '🛑 §8.20.2: decided at admission, never recomputed at build time'],
            ['state', 'operational', 'not_applicable', 'preview', null],
            ['closed_at', 'operational', 'not_applicable', 'preview', "§8.20.4's expiry trigger"],
            ['artifacts_purge_after', 'operational', 'not_applicable', 'preview', '🛑 §8.20.4: close + 7 days, stored not computed'],
            ['artifacts_purged_at', 'operational', 'not_applicable', 'preview', 'proof the sweep ran, for the retention report'],
            ['comment_external_ref', 'operational', 'not_applicable', 'preview', "the provider's own comment identifier, so an update edits rather than appends"],
            ['created_at', 'operational', 'not_applicable', 'preview', null],
            ['updated_at', 'operational', 'not_applicable', 'preview', null],
        ]);
    }

    public function down(): void
    {
        /*
         * 🛑 Refuse rather than truncate, and refuse **before** touching
         * anything.
         *
         * Narrowing the enum back would set every `preview` row to `''` —
         * MySQL's silent fallback for an out-of-range enum under a
         * non-strict mode, and a hard error under a strict one. Either way
         * the rows are no longer interpretable, and a `down()` that corrupts
         * data is worse than one that stops.
         *
         * The guard is first because it was not, once: the original ordering
         * dropped the table and its annotations and *then* threw, which left
         * the schema in the one state this method exists to prevent — no
         * `version_previews`, a still-widened enum, and the migration still
         * recorded as run. Same rule as §8.9.6: the check that decides
         * whether to proceed runs before the work, not beside it.
         */
        $previews = DB::table('project_versions')->where('kind', 'preview')->count();

        if ($previews > 0) {
            throw new RuntimeException(
                "Refusing to narrow project_versions.kind: {$previews} preview version(s) still exist. "
                .'Expire and delete them first (docup:previews:purge --all), then roll back.'
            );
        }

        Schema::dropIfExists('version_previews');
        DataClassification::forget('version_previews');

        /*
         * Back to the column as the create migration made it, default
         * included: the up() above dropped `DEFAULT 'channel'` with its
         * MODIFY, and a down() that left it dropped was found by stepping
         * each migration back (RM-771, B60-11).
         */
        DB::statement(
            "ALTER TABLE project_versions
             MODIFY COLUMN kind ENUM('channel', 'release') NOT NULL DEFAULT 'channel'"
        );
    }
};
