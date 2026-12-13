<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\OpenApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.19.1's OpenAPI document, served from the route table it describes.
 *
 * 🛑 **Served rather than committed as a file**, and that is the whole reason
 * it can be trusted. A checked-in `openapi.json` is a copy of the route table
 * that somebody has to remember to regenerate, and the first person who adds a
 * route and forgets publishes a document that lies about an endpoint a
 * generated client will call. {@see OpenApi} reads the live routes, so the
 * structural half cannot drift; `OpenApiTest` validates the declared half
 * against bodies the real kernel produced.
 *
 * 🛑 **No capability, for {@see DiscoveryController}'s reason**, and a
 * credential is still required. A `token.can:` on the document that describes
 * the whole API would refuse a narrow credential the description of the
 * endpoints it may not use — which is exactly what its holder needs in order
 * to find out that it may not use them.
 */
final class OpenApiController
{
    /** The OpenAPI document, generated from the route table it describes (§8.19.1). */
    public function __invoke(Request $request): JsonResponse
    {
        return new JsonResponse(
            OpenApi::document(),
            200,
            /*
             * The registered media type for an OpenAPI document, so a client
             * that content-negotiates finds it. `JsonResponse` would otherwise
             * say `application/json`, which is true and less useful.
             */
            ['Content-Type' => 'application/openapi+json;version='.OpenApi::SPECIFICATION],
        );
    }
}
