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
 * The probe is a TCP connect to each service's compose name and port, bounded
 * at {@see self::TIMEOUT_SECONDS}. In production neither name resolves, so the
 * cost on every boot is two failed lookups against Docker's embedded resolver,
 * not two timeouts. A name that does resolve is a development overlay, and that
 * is the finding.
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
     * The development services this process can reach.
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
