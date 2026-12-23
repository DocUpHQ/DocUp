<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition;

/**
 * The held change a decision named is no longer the newest one waiting
 * (RM-554, §8.8.7).
 *
 * The person checked one change and pressed Approve while another arrived;
 * approving "the newest" would have published the one nobody looked at and
 * recorded the checked one as superseded. Refused, so they look again.
 */
final class HeldChangeSuperseded extends \RuntimeException {}
