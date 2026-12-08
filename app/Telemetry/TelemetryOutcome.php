<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Telemetry;

/**
 * What happened when telemetry or the advisory check ran.
 *
 * 🛑 `Disabled` is an OUTCOME, not an error. §8.22.12's default is off, so the
 * commonest result of asking an installation to send telemetry is that it
 * declines — and a scheduled task that treated the privacy default as a
 * failure would turn a correct configuration into a log full of noise.
 *
 * `NoEndpoint` is separate from `Disabled` because the two need different
 * answers: one is working as intended, the other is an operator who opted in
 * and is sending nowhere.
 */
enum TelemetryOutcome: string
{
    case Sent = 'sent';
    case Rejected = 'rejected';
    case Refused = 'refused';
    case Disabled = 'disabled';
    case NoEndpoint = 'no_endpoint';
}
