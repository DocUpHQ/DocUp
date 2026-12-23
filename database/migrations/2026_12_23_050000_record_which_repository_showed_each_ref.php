<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use App\Support\Uuid;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * §8.6.15 and §8.2.8: what a sync needs to know before it says a ref is gone,
 * and what it needs to know before it takes an address (RM-449, RM-450, RM-461).
 *
 * `project_refs` says which repository showed which branch or tag. A project
 * composed from two repositories has two lists of refs, and a list from one says
 * nothing about the other's.
 *
 * `version_slug_reservations` keeps the address of a deleted version. The
 * soft-deleted row holds it for thirty days; this holds it afterwards.
 *
 * Existing installations are repaired by the next poll. `refs_compared_at` starts
 * empty, so every repository is compared once in full, webhook or not, and
 * `unlisted_by_sync` tells that comparison which versions an earlier one hid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_refs', function (Blueprint $table): void {
            $table->uuidKey();
            $table->uuidForeign('organisation_id');
            $table->uuidForeign('project_id');
            $table->uuidForeign('repository_id');

            $table->enum('ref_kind', ['branch', 'tag']);
            // Bytes, because `Main` and `main` are two branches to git.
            $table->binary('ref_name', 1020);
            $table->string('commit_sha', 64)->nullable();
            $table->datetime('seen_at', 3);

            $table->unique(['project_id', 'repository_id', 'ref_kind', 'ref_name'], 'project_refs_unique');

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->foreign('repository_id')->references('id')->on('repositories')->cascadeOnDelete();
        });

        Schema::create('version_slug_reservations', function (Blueprint $table): void {
            $table->uuidKey();
            $table->uuidForeign('organisation_id');
            $table->uuidForeign('project_id');

            $table->char('language', 5)->charset('ascii')->collation('ascii_bin');
            $table->string('slug', 80);

            // The branch or tag that had this address, which may have it back.
            $table->enum('ref_kind', ['branch', 'tag'])->nullable();
            $table->binary('ref_name', 1020)->nullable();

            /*
             * True while the branch or tag is still in the repository, so the
             * version was deleted on purpose and a sync must not bring it back.
             * Cleared when the ref goes: a ref that comes back after that is new.
             */
            $table->boolean('ref_present')->default(false);
            $table->datetime('reserved_at', 3);

            $table->unique(['project_id', 'language', 'slug'], 'version_slug_reservations_unique');

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
        });

        Schema::table('repositories', function (Blueprint $table): void {
            $table->datetime('refs_compared_at', 3)->nullable()->after('webhook_checked_at');
        });

        Schema::table('project_versions', function (Blueprint $table): void {
            $table->boolean('unlisted_by_sync')->default(false)->after('listed');
        });

        DataClassification::annotate('project_refs', [
            ['id', 'pseudonymous', 'platform', null, 'surrogate key'],
            ['organisation_id', 'pseudonymous', 'platform', 'organisations', 'tenancy'],
            ['project_id', 'pseudonymous', 'platform', 'projects', null],
            ['repository_id', 'pseudonymous', 'platform', 'repositories', '🛑 §8.6.15: whose list this ref is on'],
            ['ref_kind', 'operational', 'not_applicable', null, null],
            ['ref_name', 'pseudonymous', 'platform', null, 'a branch or tag name'],
            ['commit_sha', 'pseudonymous', 'platform', null, 'where it pointed when last seen, in this repository'],
            ['seen_at', 'operational', 'not_applicable', null, null],
        ]);

        DataClassification::annotate('version_slug_reservations', [
            ['id', 'pseudonymous', 'platform', null, 'surrogate key'],
            ['organisation_id', 'pseudonymous', 'platform', 'organisations', 'tenancy'],
            ['project_id', 'pseudonymous', 'platform', 'projects', null],
            ['language', 'operational', 'not_applicable', null, '§8.6.12: part of the key'],
            ['slug', 'pseudonymous', 'platform', null, '🛑 §8.2.8: never reused by another version'],
            ['ref_kind', 'operational', 'not_applicable', null, null],
            ['ref_name', 'pseudonymous', 'platform', null, 'the branch or tag that may have the address back'],
            ['ref_present', 'operational', 'not_applicable', null, 'true: deleted on purpose, so a sync leaves it alone'],
            ['reserved_at', 'operational', 'not_applicable', null, null],
        ]);

        DataClassification::annotate('repositories', [
            ['refs_compared_at', 'operational', 'not_applicable', null, '§8.6.15: the last comparison with the full list of refs'],
        ]);

        DataClassification::annotate('project_versions', [
            ['unlisted_by_sync', 'operational', 'not_applicable', null, '§8.6.15: hidden because its ref went, not by a person'],
        ]);

        $this->markVersionsASyncHid();
        $this->reserveDeletedSlugs();
    }

    public function down(): void
    {
        DataClassification::forget('project_versions', ['unlisted_by_sync']);
        DataClassification::forget('repositories', ['refs_compared_at']);
        DataClassification::forget('version_slug_reservations');
        DataClassification::forget('project_refs');

        Schema::table('project_versions', static fn (Blueprint $table) => $table->dropColumn('unlisted_by_sync'));
        Schema::table('repositories', static fn (Blueprint $table) => $table->dropColumn('refs_compared_at'));
        Schema::dropIfExists('version_slug_reservations');
        Schema::dropIfExists('project_refs');
    }

    /**
     * A hidden version whose last recorded change of listing was the sync's.
     *
     * One a person hid, before or after, stays hidden: the audit log says so.
     */
    private function markVersionsASyncHid(): void
    {
        DB::table('project_versions')
            ->where('listed', false)
            ->where('kind', '!=', 'preview')
            ->whereNotNull('ref_name')
            ->where(static fn (Builder $hidden): Builder => $hidden
                ->whereNotNull('ref_disappeared_at')
                ->orWhereExists(static fn (Builder $query): Builder => $query->from('audit_events')
                    ->whereColumn('audit_events.subject_id', 'project_versions.id')
                    ->where('audit_events.action', 'version.ref_disappeared')))
            ->whereNotExists(static fn (Builder $query): Builder => $query->from('audit_events')
                ->whereColumn('audit_events.subject_id', 'project_versions.id')
                ->where('audit_events.action', 'version.hidden'))
            ->update(['unlisted_by_sync' => true]);
    }

    private function reserveDeletedSlugs(): void
    {
        DB::table('project_versions')
            ->whereNotNull('deleted_at')
            ->where('kind', '!=', 'preview')
            ->orderBy('id')
            ->select(['id', 'organisation_id', 'project_id', 'language', 'slug', 'ref_kind', 'ref_name', 'ref_disappeared_at', 'deleted_at'])
            ->each(static function (stdClass $version): void {
                DB::table('version_slug_reservations')->insertOrIgnore([
                    'id' => Uuid::v7(),
                    'organisation_id' => $version->organisation_id,
                    'project_id' => $version->project_id,
                    'language' => $version->language,
                    'slug' => $version->slug,
                    'ref_kind' => $version->ref_name === null ? null : $version->ref_kind,
                    'ref_name' => $version->ref_name,
                    'ref_present' => $version->ref_name !== null && $version->ref_disappeared_at === null,
                    'reserved_at' => $version->deleted_at,
                ]);
            });
    }
};
