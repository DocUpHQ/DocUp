<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition;

/**
 * Nothing is waiting for approval on the version a decision named (RM-366).
 *
 * A distinct type so the API can answer 404 for it and the dashboard can say
 * so, rather than either treating a stale button press as a server error.
 */
final class HeldChangeMissing extends \RuntimeException {}
