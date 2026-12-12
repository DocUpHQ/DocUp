<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Session;

use Illuminate\Session\EncryptedStore as IlluminateEncryptedStore;

/**
 * The session store for `SESSION_ENCRYPT=true`, the default. {@see BinarySafeJson}
 * says why it exists.
 */
final class EncryptedStore extends IlluminateEncryptedStore
{
    use BinarySafeJson;
}
