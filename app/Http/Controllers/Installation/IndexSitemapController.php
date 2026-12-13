<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Seo\InstallationFiles;
use Illuminate\Http\Response;

/**
 * §8.2.7's own `sitemap.xml` for the documentation apex.
 *
 * The body and the headers are {@see InstallationFiles}'s, so this file and
 * its two siblings cannot disagree about which apex they describe or how long
 * it may be cached.
 */
final class IndexSitemapController
{
    /** @param  InstallationFiles  $files  the documentation apex's generated files (§8.2.7) */
    public function __construct(private readonly InstallationFiles $files) {}

    /** The documentation apex's own `sitemap.xml` (§8.2.7). */
    public function __invoke(): Response
    {
        return response($this->files->sitemap(), 200, $this->files->headers('application/xml'));
    }
}
