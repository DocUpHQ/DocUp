<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Serving;

use App\Serving\CachePolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.23.4's reference loader, at its stable path on every documentation
 * origin.
 *
 * > "The page MUST be renderer-neutral. It loads one stable loader,
 * > `/_/openapi/loader.js`, which reads the reference's renderer and settings
 * > from the request-scoped chrome payload (§8.15) and loads that renderer."
 *
 * Served like the chrome loader ({@see ChromeLoaderController}), for the same
 * reasons: the path is stable by requirement, because every reference page
 * names it, so it is privately cacheable for a short time and revalidated by
 * a strong ETag; a release's new loader reaches readers without a rebuild.
 */
final readonly class OpenApiLoaderController
{
    /** The loader, relative to the repository root. */
    public const string SOURCE = 'resources/js/openapi/loader.js';

    /** The reference loader, the same for every project and version. */
    public function __invoke(Request $request): Response
    {
        $script = $this->script();

        if ($script === null) {
            return new Response('', 503, CachePolicy::forReaderData()->headers());
        }

        [$bytes, $etag] = $script;

        $headers = [
            ...CachePolicy::forChromeLoader()->headers(),
            'Content-Type' => 'text/javascript; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'ETag' => $etag,
        ];

        $match = $request->headers->get('If-None-Match');

        if (is_string($match) && (trim($match) === '*' || in_array($etag, array_map('trim', explode(',', $match)), true))) {
            return new Response('', 304, $headers);
        }

        return new Response($bytes, 200, $headers);
    }

    /**
     * The loader's bytes and strong ETag, cached against the file's size and
     * modification time, so a release's new loader is picked up at once.
     *
     * @return array{string, string}|null
     */
    private function script(): ?array
    {
        $path = base_path(self::SOURCE);

        if (! is_file($path)) {
            return null;
        }

        /** @var array{string, string}|null */
        return Cache::rememberForever(
            'openapi:loader:'.(string) filesize($path).':'.(string) filemtime($path),
            static function () use ($path): ?array {
                $bytes = file_get_contents($path);

                return $bytes === false ? null : [$bytes, '"'.hash('sha256', $bytes).'"'];
            },
        );
    }
}
