<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

/**
 * 🛑 §8.1.3: whether MailPit or phpMyAdmin is reachable from here.
 *
 * One reading for the boot refusal and for `docup:doctor`, so the two cannot
 * disagree about what "reachable" means (RM-36, A-02).
 *
 * The probe is a TCP connect to each service's compose name and port. A name
 * that resolves is a development overlay, and that is the finding.
 *
 * ## 🛑 No page ever waits for the probe (RM-305)
 *
 * In production neither name exists, and PHP cannot bound how long it waits to
 * be told so: {@see self::TIMEOUT_SECONDS} covers the connection and not the
 * lookup. On a network with no way out nothing answers, and each page, which
 * used to probe as it booted, took 16 seconds. So the scheduler probes, once a
 * minute ({@see self::look()}), and a page reads what it found
 * ({@see self::found()}).
 */
final class DevelopmentServices
{
    /** @var array<string, int> compose service name => the port it serves on */
    public const array SERVICES = ['mailpit' => 8025, 'phpmyadmin' => 80];

    /** Long enough for a container on the same host, short enough to boot on. */
    public const float TIMEOUT_SECONDS = 0.3;

    /** @var \Closure(string, int): bool */
    private \Closure $connects;

    /**
     * @param  (\Closure(string, int): bool)|null  $connects  whether a TCP connection
     *                                                        opens; null means the real one
     */
    public function __construct(?\Closure $connects = null)
    {
        $this->connects = $connects ?? static function (string $host, int $port): bool {
            $socket = @fsockopen($host, $port, $errno, $errstr, self::TIMEOUT_SECONDS);

            if ($socket === false) {
                return false;
            }

            fclose($socket);

            return true;
        };
    }

    /**
     * Probe, and keep the answer for {@see self::found()}. Outside production
     * the services are expected, so nothing is probed and nothing is kept.
     *
     * @return list<string> what was found, in {@see self::SERVICES} order
     */
    public function look(bool $production): array
    {
        $found = $production ? $this->reachable() : [];

        if ($found === []) {
            @unlink(self::marker());
        } else {
            file_put_contents(self::marker(), implode("\n", $found), LOCK_EX);
        }

        return $found;
    }

    /**
     * What the last {@see self::look()} found. One file check: no lookup, no
     * connection, and no dependence on the cache or the database, which a page
     * may be about to report as down.
     *
     * @return list<string> compose service names, in {@see self::SERVICES} order
     */
    public function found(): array
    {
        $marker = self::marker();

        if (! is_file($marker)) {
            return [];
        }

        return array_values(array_intersect(
            array_keys(self::SERVICES),
            explode("\n", (string) @file_get_contents($marker)),
        ));
    }

    /** On the storage volume, which the application and the scheduler share. */
    public static function marker(): string
    {
        return storage_path('framework/cache/development-services.found');
    }

    /**
     * The development services this process can reach. 🛑 It may wait for a
     * name server, so nothing that answers a request may call it.
     *
     * @return list<string> compose service names, in {@see self::SERVICES} order
     */
    public function reachable(): array
    {
        $reachable = [];

        foreach (self::SERVICES as $host => $port) {
            if (($this->connects)($host, $port)) {
                $reachable[] = $host;
            }
        }

        return $reachable;
    }
}
