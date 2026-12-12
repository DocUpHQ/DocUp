<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Seo\InstallationFiles;
use Illuminate\Http\Response;

/**
 * 🛑 `robots.txt` saying `Disallow: /`, for a host with nothing a crawler
 * should have: the dashboard origin and the bare preview apex.
 *
 * It exists because **an absent `robots.txt` means "crawl everything"**. A 404
 * here is not the neutral outcome, it is the permissive one given by accident
 * — which is exactly what the installation did until Phase 36, when Laravel's
 * shipped `public/robots.txt` was found shadowing every host's file from the
 * document root, before PHP was reached.
 */
final class DisallowCrawlingController
{
    /** @param  InstallationFiles  $files  the documentation apex's generated files (§8.2.7) */
    public function __construct(private readonly InstallationFiles $files) {}

    /** A `robots.txt` that disallows everything, for a host with nothing to crawl. */
    public function __invoke(): Response
    {
        return response($this->files->disallow(), 200, $this->files->headers('text/plain; charset=utf-8'));
    }
}
