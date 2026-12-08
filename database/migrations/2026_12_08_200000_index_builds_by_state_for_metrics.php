<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Operations\SchemaChangeKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 🛑 §15.1's queue-wait gauge needs this index, and a scrape without it is a
 * full table scan every fifteen seconds.
 *
 * "Queue wait by organisation" is `MIN(queued_at) … WHERE state = 'queued'
 * GROUP BY organisation_id`. `builds` carried no index leading with `state`:
 * the two that mention it, `builds_project_version_id_state_index` and
 * `builds_component_id_state_index`, lead with something else and cannot serve
 * a bare state predicate. So the gauge would have scanned every build row ever
 * created, on every scrape, for a figure whose answer is a handful of rows.
 *
 * 🛑 A pull-based monitoring system makes query cost a *recurring* cost at a
 * cadence the application does not choose. That is the thing to get right about
 * a metrics endpoint: a 50 ms query is nothing until Prometheus asks for it
 * 5,760 times a day, and then it is a background load an operator cannot see
 * the source of. §15.1's endpoint is read at scrape time precisely so it holds
 * no state; the price of that choice is that every query behind it must be
 * bounded, and this index is what makes two of them so.
 *
 * `(state, queued_at)` and not `(state)` alone: the leading column prunes to
 * the queued builds, and the second lets MySQL read `MIN(queued_at)` from the
 * index in order rather than sorting what it found. §15.1's publish-lag gauge
 * filters on `state` too (`success_unpublished`) and takes the prefix; its
 * matching set is an anomaly rather than a norm, so the sort it still does is
 * over a few rows.
 *
 * Expand-only under §10.9's rule, and `SchemaChange` classifies `CREATE INDEX`
 * as {@see SchemaChangeKind::Expand} — a previous release's code
 * runs against this schema unchanged, so it needs no contract ledger entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('builds', function (Blueprint $table): void {
            $table->index(['state', 'queued_at'], 'builds_state_queued_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('builds', function (Blueprint $table): void {
            $table->dropIndex('builds_state_queued_at_index');
        });
    }
};
