<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Fixtures\AuditReach;

use App\Audit\ActorType;
use App\Audit\Audit;
use Illuminate\Support\Facades\DB;

/** Records an audit event itself, inside a transaction's closure. */
final class RecordsDirectly implements Recorder
{
    /** Record the fixture's event. */
    public function record(): void
    {
        DB::transaction(static function (): void {
            Audit::record(action: 'fixture.recorded', actorType: ActorType::System);
        });
    }
}
