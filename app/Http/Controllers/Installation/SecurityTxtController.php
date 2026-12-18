<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Seo\InstallationFiles;
use Illuminate\Http\Response;

/**
 * The installation's `security.txt` (RFC 9116), on DocUp's own hosts only:
 * the dashboard and the bare documentation apex (RM-314).
 *
 * 🛑 It was `public/.well-known/security.txt`, and the edge serves an existing
 * file from the document root before PHP runs, on every host. So every
 * documentation domain answered with the installation's contact, customers'
 * own domains included, and a customer's own `security.txt` in its build was
 * shadowed. RFC 9116 makes the file speak for the domain it is served from,
 * and a customer's domain speaks for the customer. The maintainer chose this
 * on 2026-12-18: DocUp's own hosts only. A documentation host's
 * `/.well-known/security.txt` is now an ordinary path its build may answer.
 */
final class SecurityTxtController
{
    /** @param  InstallationFiles  $files  supplies the installation files' response headers */
    public function __construct(private readonly InstallationFiles $files) {}

    /**
     * The file as shipped in `resources/well-known/security.txt`.
     *
     * @throws \RuntimeException when the file is missing from the release
     */
    public function __invoke(): Response
    {
        $path = resource_path('well-known/security.txt');
        $body = is_file($path) ? file_get_contents($path) : false;

        if ($body === false) {
            throw new \RuntimeException('resources/well-known/security.txt is missing from this release');
        }

        return response($body, 200, $this->files->headers('text/plain; charset=utf-8'));
    }
}
