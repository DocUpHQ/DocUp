<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Tls;

use App\Egress\TlsHandshake;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;

/**
 * 🛑 Watches the certificate the operator supplies for this installation's own
 * zones, and warns before it expires (§8.10.10, RM-48).
 *
 * DocUp does not obtain this certificate, so it cannot renew it. Every default
 * subdomain depends on it, so its expiry takes every project offline at once.
 * The installation's owners hear at 30, 14 and 7 days, then every day until a
 * new one is served, expired or not.
 *
 * What is **served** is what is read, over a real handshake. The operator may
 * have renewed the file and not reloaded the edge, and the file would look
 * fine.
 */
final readonly class WildcardExpiry
{
    /** Days before expiry at which to warn; inside the last, every day. */
    public const array WARN_AT_DAYS = [30, 14, 7];

    /**
     * @param  TlsHandshake  $handshake  connects to the host as a client would
     * @param  Notifications  $notifications  tells the installation's owners
     * @param  Repository  $cache  remembers which warnings have gone
     */
    public function __construct(
        private TlsHandshake $handshake,
        private Notifications $notifications,
        private Repository $cache,
    ) {}

    /**
     * Read the certificate each zone is serving.
     *
     * @return list<ServedCertificate>
     */
    public function served(): array
    {
        $served = [];

        foreach (WildcardZones::probeHosts() as $zone => $host) {
            $result = $this->handshake->probe($host);
            $validTo = $result['certificate']['validTo_time_t'] ?? null;
            $printed = $result['certificate']['docup_fingerprint'] ?? null;
            $read = is_numeric($validTo) && is_string($printed);
            $error = $result['trusted'] ? null : ($result['error'] ?? 'the handshake failed');

            /*
             * 🛑 Nothing read: the certificate DocUp holds for the zone, if it
             * holds one (RM-608). An imported certificate that expired is
             * withheld, the edge asks to issue, issuance is refused in DocUp's
             * own zone, and the handshake has no certificate to read, so the
             * daily warning stopped on the day every project went offline and
             * doctor fell from a failure to a warning.
             */
            $stored = $read ? null : app(CertificateStore::class)->activeFor($host);

            $served[] = new ServedCertificate(
                zone: $zone,
                notAfter: $read ? Carbon::createFromTimestampUTC((int) $validTo) : $stored?->not_after,
                fingerprint: $read ? $printed : ($stored?->sha256Fingerprint() ?? $stored?->fingerprint),
                error: $error,
            );
        }

        return $served;
    }

    /**
     * Send the warnings that are due, one per certificate and not per zone:
     * one certificate usually covers them all.
     *
     * @param  list<ServedCertificate>  $served
     * @return int how many certificates were warned about now
     */
    public function warn(array $served): int
    {
        $now = Carbon::now();
        $due = [];

        foreach ($served as $certificate) {
            $days = $certificate->daysLeft($now);
            $stage = $days === null ? null : self::stage($days);

            if ($stage !== null) {
                $due["{$certificate->fingerprint}:{$stage}"][] = $certificate;
            }
        }

        $warned = 0;

        foreach ($due as $key => $certificates) {
            $key = 'tls.wildcard_warned:'.$key;

            if (! $this->cache->add($key, true, $now->copy()->addDays(self::WARN_AT_DAYS[0] + 1))) {
                continue;
            }

            $told = $this->notifications->tellInstallationOwners(NotificationEvent::WildcardExpiring, [
                'host' => implode(', ', array_map(static fn (ServedCertificate $one): string => $one->zone, $certificates)),
                'expires' => (string) $certificates[0]->notAfter?->format('Y-m-d H:i').' UTC',
            ]);

            // Nobody heard, so the next run says it again.
            if ($told === 0) {
                $this->cache->forget($key);

                continue;
            }

            $warned++;
        }

        return $warned;
    }

    /**
     * Which warning a certificate is at, or null when it is not at one.
     *
     * A stage and not an exact day: a scheduler that was down on day 30 warns
     * on day 29 instead of not at all. Inside the last, every day is a stage.
     */
    private static function stage(int $days): ?int
    {
        [$first, $second, $daily] = self::WARN_AT_DAYS;

        if ($days > $first) {
            return null;
        }

        if ($days > $second) {
            return $first;
        }

        return $days > $daily ? $second : $days;
    }
}
