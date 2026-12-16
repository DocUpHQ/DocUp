<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Tls;

use Illuminate\Support\Carbon;

/**
 * The certificate one of the installation's own zones is serving (§8.10.10).
 *
 * Unlike {@see TlsProbe}, an untrusted certificate keeps its expiry: one that
 * expired yesterday is untrusted, and its date is the whole diagnosis.
 */
final readonly class ServedCertificate
{
    /**
     * @param  string  $zone  the zone as a certificate names it, `*.docs.example.com`
     * @param  Carbon|null  $notAfter  null when no certificate could be read
     * @param  string|null  $fingerprint  null when no certificate could be read
     * @param  string|null  $error  why the handshake was not trusted, or null when it was
     */
    public function __construct(
        public string $zone,
        public ?Carbon $notAfter,
        public ?string $fingerprint,
        public ?string $error,
    ) {}

    /** Whole days until it expires: negative once it has, null when unread. */
    public function daysLeft(Carbon $now): ?int
    {
        return $this->notAfter === null
            ? null
            : (int) floor(($this->notAfter->getTimestamp() - $now->getTimestamp()) / 86400);
    }
}
