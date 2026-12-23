<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Retention\Retention;
use App\Retention\RetentionClass;

/**
 * §8.22.8: a retention setting outside its bounds is clamped, and said so.
 *
 * An operator who set DOCUP_AUDIT_RETENTION_DAYS=30 kept records for 365 days,
 * and `config/retention.php` said doctor would report it. It did not
 * (RM-780, B37-6).
 */
final class RetentionClampCheck implements DoctorCheck
{
    private const string LABEL = 'Retention settings in force';

    /** @param  Retention  $retention  the registry of what is kept and for how long */
    public function __construct(private readonly Retention $retention) {}

    public function run(DoctorReport $report): void
    {
        $clamped = [];

        foreach (RetentionClass::cases() as $class) {
            if ($this->retention->clamped($class)) {
                $clamped[] = sprintf('%s (%s) is kept %d days', $class->value, $this->retention->variable($class) ?? 'no setting', $this->retention->days($class));
            }
        }

        if ($clamped === []) {
            $report->pass(self::LABEL, 'every retention setting is within its bounds', 'SPEC 8.22.8');

            return;
        }

        $report->warn(
            self::LABEL,
            'outside its bounds, so clamped: '.implode('; ', $clamped).'. `docup:retention:report` gives the bounds.',
            'SPEC 8.22.8',
        );
    }
}
