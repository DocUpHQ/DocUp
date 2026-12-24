<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * §8.10.20, §8.10.5: a project's default subdomain is stored proven (RM-798,
 * B17-14).
 *
 * It was stored pending, so it held no `claimed_host` and the unique index did
 * not apply: two organisations creating a project with the same short name at
 * once could both hold it. New rows are now written proven, as a preview host
 * is, by the installation's ownership of the apex. This brings the rows
 * written before into line.
 *
 * 🛑 Oldest first, and one row per hostname. Where the race already left two
 * rows, the oldest is the one serving took, so it is the one proven; the
 * other stays pending, as it was. Proving
 * both would break the unique index and fail the upgrade.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('domains')
            ->where('kind', 'default_subdomain')
            ->whereNull('verified_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'host', 'created_at']);

        foreach ($rows as $row) {
            $held = DB::table('domains')->where('claimed_host', $row->host)->exists();

            if ($held) {
                continue;
            }

            DB::table('domains')->where('id', $row->id)->update([
                'state' => DB::raw("IF(`state` = 'pending', 'active', `state`)"),
                'verification_method' => 'parent_claim',
                'verified_at' => $row->created_at ?? now(),
            ]);
        }
    }

    /** Left proven: a pending default subdomain is the defect this fixed. */
    public function down(): void {}
};
