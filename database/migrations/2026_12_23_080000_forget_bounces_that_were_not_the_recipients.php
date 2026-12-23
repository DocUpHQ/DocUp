<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * §8.18.4: send again to the addresses a mail-server outage silenced (RM-472).
 *
 * Every failure to send was recorded against its recipient, and those that
 * looked permanent had no end. The server's own words were kept, so the ones
 * that were not an answer about the recipient can be told apart. An address that
 * really is gone is refused again by the next message to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('notification_suppressions')
            ->whereIn('reason', ['hard_bounce', 'soft_bounce'])
            ->where(static fn ($query) => $query
                ->whereNull('detail')
                ->orWhereNot('detail', 'like', 'Expected response code "250/251/252" but got%'))
            ->delete();
    }

    public function down(): void
    {
        // Nothing to put back: the rows were wrong, and the schema is unchanged.
    }
};
