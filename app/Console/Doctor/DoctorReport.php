<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor;

/**
 * The rows one `docup:doctor` run has found, in the order the checks recorded them.
 *
 * Every row carries its section reference, so a finding always says which part
 * of the specification makes it a finding (SPEC 8.1.9).
 */
final class DoctorReport
{
    /** @var list<array{status: string, check: string, detail: string, ref: string}> */
    private array $results = [];

    /**
     * Records a check that found nothing wrong.
     *
     * @param  string  $check  the row's name, as the operator reads it
     * @param  string  $detail  what was checked, in a sentence
     * @param  string  $ref  the section that requires it, such as `SPEC 8.1.9`
     */
    public function pass(string $check, string $detail, string $ref): void
    {
        $this->results[] = ['status' => 'pass', 'check' => $check, 'detail' => $detail, 'ref' => $ref];
    }

    /**
     * Records a finding that is worth the operator's attention and does not fail the run.
     *
     * @param  string  $check  the row's name, as the operator reads it
     * @param  string  $detail  what is wrong and what it costs
     * @param  string  $ref  the section that requires it
     */
    public function warn(string $check, string $detail, string $ref): void
    {
        $this->results[] = ['status' => 'warn', 'check' => $check, 'detail' => $detail, 'ref' => $ref];
    }

    /**
     * Records a finding that fails the run: `docup:doctor` exits non-zero.
     *
     * @param  string  $check  the row's name, as the operator reads it
     * @param  string  $detail  what is wrong, what it costs and how to fix it
     * @param  string  $ref  the section that requires it
     */
    public function fail(string $check, string $detail, string $ref): void
    {
        $this->results[] = ['status' => 'fail', 'check' => $check, 'detail' => $detail, 'ref' => $ref];
    }

    /**
     * Records a check that a later phase delivers.
     *
     * 🛑 No caller as of Phase 36, and kept deliberately. §8.1.9's list is
     * complete, so nothing is pending today. The MECHANISM is why this stays:
     * the alternative to a `pending` row is a check that is simply absent, and
     * an absent check is read as a check that passed. A phase that defers one
     * has somewhere honest to say so, in the output the operator is already
     * reading, and the command still counts and prints the status.
     *
     * @param  string  $check  the row's name, as the operator reads it
     * @param  string  $detail  which phase delivers it, and what is unchecked meanwhile
     * @param  string  $ref  the section that requires it
     */
    public function pending(string $check, string $detail, string $ref): void
    {
        $this->results[] = ['status' => 'pending', 'check' => $check, 'detail' => $detail, 'ref' => $ref];
    }

    /**
     * Whether any check recorded a failure.
     */
    public function hasFailures(): bool
    {
        return in_array('fail', array_column($this->results, 'status'), true);
    }

    /**
     * Every row, in the order the checks recorded them.
     *
     * @return list<array{status: string, check: string, detail: string, ref: string}>
     */
    public function results(): array
    {
        return $this->results;
    }
}
