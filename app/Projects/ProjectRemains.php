<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Auth\Providers\Bindings;
use App\Auth\RoleAssignments;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 What a purged project leaves behind that its cascade cannot reach
 * (§8.22.6, RM-685).
 *
 * These rows name the project by `scope_id`, or by a `project_id` with no
 * foreign key, so deleting the project row took none of them: its sign-in
 * secrets, its readers' names, its theme, its tokens and invitations, its
 * flag overrides and its notification subscriptions all outlived it, out of
 * reach of every page and command. Each goes through its owner where one
 * exists, so the rules that owner keeps (an epoch bump, a sole writer) still
 * hold. `ProjectPurgeOwnersTest` lists every such table, so a new one is not
 * forgotten.
 */
final class ProjectRemains
{
    /** The tables cleared here by scope, beside the two owners' own. */
    public const array SCOPED = ['api_tokens', 'invitations', 'feature_flag_overrides', 'theme_revisions', 'theme_assets'];

    /** The tables that name a project by a `project_id` with no foreign key. */
    public const array UNCONSTRAINED = ['notification_subscriptions', 'notification_digest_items'];

    /**
     * Clear them, before the project row goes.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string  $organisationId  raw 16 bytes
     */
    public static function forget(string $projectId, string $organisationId): void
    {
        app(Bindings::class)->releaseProject($projectId);
        app(RoleAssignments::class)->projectPurged($projectId, $organisationId);

        foreach (self::SCOPED as $table) {
            DB::table($table)->where('scope_type', 'project')->where('scope_id', $projectId)->delete();
        }

        // A theme revision for one of the project's mounts or versions: those rows cascade, the revisions did not.
        DB::table('theme_revisions')->where('scope_type', 'version')
            ->whereIn('scope_id', DB::table('project_versions')->where('project_id', $projectId)->select('id'))->delete();
        DB::table('theme_revisions')->where('scope_type', 'mount')
            ->whereIn('scope_id', DB::table('domain_mounts')->where('project_id', $projectId)->select('id'))->delete();

        foreach (self::UNCONSTRAINED as $table) {
            DB::table($table)->where('project_id', $projectId)->delete();
        }
    }
}
