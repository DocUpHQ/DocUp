<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * §8.6.3's latch, for the projects it missed (RM-448).
 *
 * `has_ever_been_guarded` was set only when somebody made one version private.
 * A project that was itself private and then opened never got it, so its next
 * branch was born public.
 *
 * Three kinds of evidence that a project was guarded, any one of which is
 * enough: the audit log says its visibility once was not public; it still has a
 * version that is not public; or it has an access rule that keeps somebody out.
 * The audit log alone would miss a project older than the log's retention.
 *
 * Setting the latch where it was not needed costs one thing: a new branch
 * starts private, and somebody has to open it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('projects')
            ->where('has_ever_been_guarded', false)
            ->where(function (Builder $guarded): void {
                $guarded
                    ->whereExists(static fn (Builder $query): Builder => $query->from('project_versions')
                        ->whereColumn('project_versions.project_id', 'projects.id')
                        ->where('project_versions.visibility', '!=', 'public'))
                    ->orWhereExists(static fn (Builder $query): Builder => $query->from('audit_events')
                        ->whereColumn('audit_events.subject_id', 'projects.id')
                        ->where('audit_events.action', 'project.visibility.changed')
                        ->where('audit_events.payload->from', '!=', 'public'))
                    ->orWhereExists(static fn (Builder $query): Builder => $query->from('reader_policy_rules')
                        ->join('reader_policies', 'reader_policies.id', '=', 'reader_policy_rules.policy_id')
                        ->whereColumn('reader_policies.project_id', 'projects.id')
                        ->where(static fn (Builder $rule): Builder => $rule
                            ->where('reader_policy_rules.effect', 'deny')
                            ->orWhereNull('reader_policy_rules.requirement->leaf')
                            ->orWhere('reader_policy_rules.requirement->leaf', '!=', 'public')));
            })
            ->update(['has_ever_been_guarded' => true]);
    }

    /** 🛑 A latch is never cleared: which projects had it before is not recorded, and guessing would open one. */
    public function down(): void {}
};
