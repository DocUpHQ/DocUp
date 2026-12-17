<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\DevelopmentServices;
use Illuminate\Console\Command;

/**
 * `docup:development-services` — look for MailPit and phpMyAdmin, and leave
 * the answer where a page can read it (§8.1.3).
 *
 * The scheduler runs it every minute. {@see DevelopmentServices} says why no
 * page looks for itself.
 */
final class DevelopmentServicesCommand extends Command
{
    protected $signature = 'docup:development-services';

    protected $description = 'Look for MailPit and phpMyAdmin, which production refuses to serve beside (SPEC 8.1.3)';

    /** Look once, and keep what was found. */
    public function handle(DevelopmentServices $services): int
    {
        $found = $services->look(production: app()->environment('production'));

        $this->line($found === [] ? 'nothing found' : 'reachable: '.implode(', ', $found));

        return self::SUCCESS;
    }
}
