<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Session;

use Illuminate\Session\Store as IlluminateStore;

/**
 * The session store for `SESSION_ENCRYPT=false`. {@see BinarySafeJson} says why.
 */
final class Store extends IlluminateStore
{
    use BinarySafeJson;
}
