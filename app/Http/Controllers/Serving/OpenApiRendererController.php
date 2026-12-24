<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Serving;

use App\Artifacts\OpenApiRenderers;
use App\Serving\CachePolicy;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.23.5's renderer files: "vendored at pinned versions, built into DocUp's
 * release and served content-addressed under `/_/openapi/` (§20.2)".
 *
 * 🛑 Only a file the release's manifest lists for that renderer is served
 * ({@see OpenApiRenderers::file()}); the route takes two path segments and neither
 * reaches the filesystem as written. These are DocUp's own bytes, not
 * documentation, so §4.3/2's rule about documentation bytes does not apply,
 * and they are the same for every reader, which is why they may be cached
 * publicly ({@see CachePolicy::forOpenApiRenderer()}).
 */
final readonly class OpenApiRendererController
{
    /**
     * One content-addressed renderer file.
     *
     * 🛑 The parameters are read by name. On a default subdomain the route
     * also captures the host's label, and Laravel hands an invokable
     * controller its route parameters by position, so a signature naming
     * `$renderer` received the label: every renderer file answered 404.
     */
    public function __invoke(Request $request): Response
    {
        $renderer = $request->route('renderer');
        $file = $request->route('file');

        $path = is_string($renderer) && is_string($file) ? OpenApiRenderers::file($renderer, $file) : null;

        if ($path === null) {
            return new Response('', 404, [...CachePolicy::forReaderData()->headers(), 'X-Content-Type-Options' => 'nosniff']);
        }

        return new BinaryFileResponse($path, 200, [
            ...CachePolicy::forOpenApiRenderer()->headers(),
            'Content-Type' => str_ends_with($file, '.css') ? 'text/css; charset=utf-8' : 'text/javascript; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
