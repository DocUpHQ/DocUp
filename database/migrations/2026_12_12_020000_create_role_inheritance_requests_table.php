<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 🛑 §8.2.9's "optional dual approval" for the role-inheritance opt-out
 * (Phase 42, RM-77 A-13).
 *
 * > "Projects MUST be able to opt out of organisation-level role inheritance
 * > by a single audited flag, with optional dual approval."
 *
 * The flag and its audit event existed (`Project::setOrganisationRoleInheritance`);
 * nothing could set it, and nothing could ask a second person first. The
 * organisation's switch says whether a change needs a second approver; a
 * request records the first person's intent until a different person with the
 * same authority approves it, or it lapses.
 *
 * Why an organisation switch rather than always-on: §8.2.9 says "optional",
 * and a one-administrator organisation could never change the flag at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table): void {
            $table->boolean('inheritance_change_approval')->default(false)->after('mfa_required');
        });

        DataClassification::annotate('organisations', [
            ['inheritance_change_approval', 'operational', 'not_applicable', null, '§8.2.9: a second approver for the opt-out'],
        ]);

        Schema::create('role_inheritance_requests', function (Blueprint $table): void {
            $table->uuidKey();
            $table->uuidForeign('organisation_id');
            $table->uuidForeign('project_id');

            // The value asked for: false opts the project out of inheritance.
            $table->boolean('inherit');

            $table->uuidForeign('requested_by');
            $table->uuidForeign('decided_by', nullable: true);

            // pending, approved, superseded. Lapsed is `expires_at` in the past.
            $table->string('state', 16)->collation('ascii_bin')->default('pending');

            $table->datetime('expires_at', 3);
            $table->datetime('decided_at', 3)->nullable();
            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();

            $table->index(['project_id', 'state'], 'role_inheritance_requests_project_state_index');

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
            $table->foreign('requested_by')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('decided_by')->references('id')->on('users')->nullOnDelete();
        });

        DataClassification::annotate('role_inheritance_requests', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', null, 'tenancy key (§8.2.1)'],
            ['project_id', 'operational', 'not_applicable', null, '§8.2.9: the project whose flag would change'],
            ['inherit', 'operational', 'not_applicable', null, 'the value asked for'],
            ['requested_by', 'operational', 'not_applicable', null, 'the first approver; the audit chain names them too'],
            ['decided_by', 'operational', 'not_applicable', null, '🛑 §8.2.9: never the requester'],
            ['state', 'operational', 'not_applicable', null, 'pending, approved or superseded'],
            ['expires_at', 'operational', 'not_applicable', null, 'a request lapses rather than waiting for ever'],
            ['decided_at', 'operational', 'not_applicable', null, null],
            ['created_at', 'operational', 'not_applicable', null, null],
            ['updated_at', 'operational', 'not_applicable', null, null],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('role_inheritance_requests');

        DataClassification::forget('role_inheritance_requests', [
            'id', 'id_text', 'organisation_id', 'project_id', 'inherit', 'requested_by', 'decided_by',
            'state', 'expires_at', 'decided_at', 'created_at', 'updated_at',
        ]);

        Schema::table('organisations', function (Blueprint $table): void {
            $table->dropColumn('inheritance_change_approval');
        });

        DataClassification::forget('organisations', ['inheritance_change_approval']);
    }
};
