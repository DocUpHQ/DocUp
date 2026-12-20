<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** A queued job that fails, so a test can watch the worker report it. */
final class SentryProbeJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** @throws \RuntimeException always */
    public function handle(): never
    {
        throw new \RuntimeException('queued job failed on purpose');
    }
}
