<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Seo\AiCrawlers;
use Illuminate\Support\Carbon;

/**
 * §8.24.17: the AI user agents a project's robots.txt can name come "from a
 * list DocUp ships and updates with its releases", and this row reports when
 * that list was last reviewed.
 *
 * A list that has fallen behind refuses nothing it does not know, and the
 * crawlers it misses are the newest, which are the ones an administrator who
 * chose "refuse" most meant to reach. Past {@see self::STALE_DAYS} it warns,
 * so an operator who has not upgraded in a while knows the choice is weaker
 * than it reads. Never a failure: it is a request either way.
 */
final class AiCrawlerListCheck implements DoctorCheck
{
    /** How old the list may be before the row warns. */
    public const int STALE_DAYS = 180;

    public function run(DoctorReport $report): void
    {
        $list = AiCrawlers::list();
        $reviewed = Carbon::parse($list['reviewed']);
        $age = (int) $reviewed->diffInDays(Carbon::now(), absolute: true);
        $summary = count($list['agents']).' agents, list reviewed '.$reviewed->toDateString();

        if ($age > self::STALE_DAYS) {
            $report->warn(
                'AI crawler list',
                $summary.', '.$age.' days ago. Newer AI crawlers may be missing; a DocUp release updates the list.',
                'SPEC 8.24.17',
            );

            return;
        }

        $report->pass('AI crawler list', $summary, 'SPEC 8.24.17');
    }
}
