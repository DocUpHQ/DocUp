<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Branding\BrandingToken;
use App\Branding\TokenRegistry;
use Illuminate\Http\JsonResponse;

/**
 * §8.19.1's "branding tokens": §8.15.3's token catalogue — every name a theme
 * revision may set, its type, its bounds and the deepest level that may set
 * it (RM-26 O-05).
 *
 * Read-only by construction: the catalogue is code (core tokens and plugin
 * extensions), not configuration, so a theme author's client learns what it
 * may write here and writes it through a theme revision.
 */
final class BrandingTokenController
{
    /** §8.15.3's token catalogue: every name a theme revision may set, with its type and bounds. */
    public function index(): JsonResponse
    {
        return new JsonResponse([
            'data' => array_values(array_map(
                static fn (BrandingToken $token): array => Presenter::brandingToken($token),
                TokenRegistry::all(),
            )),
        ]);
    }
}
