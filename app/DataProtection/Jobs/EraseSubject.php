<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\DataProtection\Jobs;

use App\DataProtection\DataSubject;
use App\DataProtection\Erasures;
use App\DataProtection\SubjectLookup;
use App\Support\Uuid;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Erases one subject's platform personal data in a worker (§8.22.9, RM-192).
 *
 * 🛑 The payload is the subject's identifier and never their address. A queued
 * row outlives the erasure when a job fails, so an address in it would be the
 * personal data the erasure was asked to remove. The job looks the address up
 * itself, in the moment before it erases it.
 */
final class EraseSubject implements ShouldQueue
{
    use Queueable;

    /** Erasure is one transaction: it happened or it did not, and an operator asks again. */
    public int $tries = 1;

    /** An hour: without a limit of its own the worker would stop it at 60 seconds. */
    public int $timeout = 3600;

    /** Text, because a queued payload is JSON and sixteen raw bytes are not. */
    private readonly string $subjectId;

    /** @param  string  $subjectId  raw 16 bytes; queued as text */
    public function __construct(private readonly DataSubject $subject, string $subjectId)
    {
        $this->subjectId = Uuid::toText($subjectId);
    }

    /**
     * Erase the subject, as `docup:erase --now` does: no actor, because
     * nobody was signed in at the console that asked.
     */
    public function handle(SubjectLookup $lookup, Erasures $erasures): void
    {
        $found = $lookup->find($this->subject, $this->subjectId);

        if ($found !== null) {
            $erasures->erase($this->subject, $found['id'], $found['email'], null, 'console');
        }
    }

    /** 🛑 Said loudly: a person who asked to be erased still has their data here. */
    public function failed(?\Throwable $failure): void
    {
        Log::critical('erasure.failed', [
            'subject_type' => $this->subject->value,
            'subject' => $this->subjectId,
            'exception' => $failure === null ? null : $failure::class,
        ]);
    }
}
