<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Seo\InstallationFiles;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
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
     * The file as shipped in `resources/well-known/security.txt`, with the
     * Canonical line for the address requested, and the installation's own
     * contact and expiry where it has set them.
     *
     * 🛑 Canonical names the address the file was fetched from. It named the
     * file on GitHub, and RFC 9116 section 2.5.2 tells a reader to distrust a
     * copy fetched from an address Canonical does not list: a scanner that
     * follows the standard discarded the contact (RM-783, B42-7).
     *
     * @throws \RuntimeException when the file is missing from the release
     */
    public function __invoke(Request $request): Response
    {
        $path = resource_path('well-known/security.txt');
        $body = is_file($path) ? file_get_contents($path) : false;

        if ($body === false) {
            throw new \RuntimeException('resources/well-known/security.txt is missing from this release');
        }

        $contacts = $this->contacts();

        if ($contacts !== []) {
            $body = (string) preg_replace('/^Contact: .*\R/m', '', $body);
            $body = (string) preg_replace('/^(Policy: )/m', implode('', array_map(static fn (string $c): string => 'Contact: '.$c."\n", $contacts)).'$1', $body, 1);
        }

        $expires = $this->expires();

        if ($expires !== null) {
            $body = (string) preg_replace('/^Expires: .*$/m', 'Expires: '.$expires, $body);
        }

        $canonical = 'Canonical: https://'.$request->getHost().'/.well-known/security.txt';
        $body = (string) preg_replace('/^(Preferred-Languages: .*)$/m', '$1'."\n".$canonical, $body, 1);

        return response($body, 200, $this->files->headers('text/plain; charset=utf-8'));
    }

    /**
     * The installation's own contacts: `mailto:` and `https:` addresses only,
     * since anything else is not an address a finder can use.
     *
     * @return list<string>
     */
    private function contacts(): array
    {
        $configured = config('docup.security_txt.contact');

        if (! is_string($configured)) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $configured)),
            static fn (string $c): bool => preg_match('~^(mailto:[^\s@]+@[^\s@]+|https://\S+)$~', $c) === 1,
        ));
    }

    /** The installation's expiry, as RFC 9116's date-time, when it has set a valid one. */
    private function expires(): ?string
    {
        $configured = config('docup.security_txt.expires');

        if (! is_string($configured) || trim($configured) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($configured), 'UTC')->utc()->format('Y-m-d\TH:i:s.v\Z');
        } catch (\Throwable) {
            return null;
        }
    }
}
