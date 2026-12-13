<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor;

/**
 * One of `docup:doctor`'s checks (SPEC 8.1.9).
 *
 * A check reports what is wrong, why it matters and the section that says so,
 * never only a red cross: SPEC 8.1.9's reasoning is that an evaluator is lost to
 * configuration failures the application could have detected and explained.
 * Each implementation is resolved from the container, so it takes what it
 * needs in its constructor, and it must not throw: a check that cannot
 * determine its answer records that as its finding, because one exception
 * would hide every row after it.
 */
interface DoctorCheck
{
    /**
     * Inspects the installation and records one or more rows in the report.
     */
    public function run(DoctorReport $report): void;
}
