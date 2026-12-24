<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Console\Concerns\KeepsJsonOutputClean;
use App\Models\Domain;
use App\Tls\TlsProbe;
use App\Tls\TlsProber;
use App\Tls\WildcardExpiry;
use Illuminate\Console\Command;

/**
 * `docup:tls:probe` — §8.10.17's six-hourly handshake prober.
 *
 * 🛑 This command is the **only** thing in the installation that can notice
 * an issuance failure. §8.10.17 is explicit that "the proxy never calls the
 * permission endpoint back on issuance failure", so a domain whose
 * certificate the CA refused looks, from every table and every screen,
 * exactly like one that is working — until a reader reports a TLS error.
 *
 * It follows that a scheduler which is not running turns this from a safety
 * net into nothing at all, silently. `docup:doctor` reports the scheduler
 * for that reason, because a compose file that never runs `schedule:work`
 * would otherwise fail nothing.
 */
final class ProbeTlsCommand extends Command
{
    use KeepsJsonOutputClean;

    protected $signature = 'docup:tls:probe
        {--host= : Probe one hostname instead of every active domain}
        {--json : Machine-readable output}';

    protected $description = 'Handshake with every serving domain and record expiry, issuer and error';

    /** Handshake with every serving domain and record expiry, issuer and error (§8.10.17). */
    public function handle(TlsProber $prober, WildcardExpiry $wildcards): int
    {
        $host = $this->option('host');

        // The installation's own zones have no domain row to sweep (§8.10.10).
        $warned = is_string($host) && $host !== '' ? 0 : $wildcards->warn($wildcards->served());

        $named = is_string($host) && $host !== '';
        $probes = $named ? $this->one($prober, $host) : $prober->run();

        /*
         * 🛑 A named host is a question about that host: no row, or a failed
         * handshake, exits 1. A monitor with a mistyped --host was green for
         * ever (RM-802, B26-13). The scheduled sweep, which names none, keeps
         * the exit-0 rule below.
         */
        $namedFailed = $named && ($probes === [] || ! $probes[0]->ok());

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'probes' => array_map(static fn (TlsProbe $probe): array => [
                    'host' => $probe->host,
                    'ok' => $probe->ok(),
                    'issuer' => $probe->issuer,
                    'not_after' => $probe->notAfter?->toIso8601String(),
                    'fingerprint' => $probe->fingerprint,
                    'error' => $probe->error,
                ], $probes),
                'wildcard_warnings' => $warned,
            ], JSON_THROW_ON_ERROR));

            return $namedFailed ? self::FAILURE : self::SUCCESS;
        }

        if ($warned > 0) {
            $this->warnAside('The certificate for this installation\'s own addresses needs renewing; its owners have been told.');
        }

        $failed = 0;

        foreach ($probes as $probe) {
            if ($probe->ok()) {
                $this->components->twoColumnDetail(
                    $probe->host,
                    $probe->issuer.' until '.$probe->notAfter?->toDateString(),
                );

                continue;
            }

            $failed++;
            $this->components->twoColumnDetail($probe->host, '<fg=red>'.$probe->error.'</>');
        }

        if ($probes === []) {
            $this->components->info('No domain is currently serving.');
        }

        /*
         * 🛑 Exit 0 even when a probe failed, and the reason is operational
         * rather than philosophical. This runs from the scheduler; a
         * non-zero exit marks the scheduled task as failed, and a single
         * domain whose owner has taken their DNS down would then report the
         * whole installation's TLS monitoring as broken, every six hours,
         * until somebody muted it. The failures are rows and log lines,
         * which is what an operator can act on one at a time.
         */
        if ($failed > 0) {
            $this->warnAside($failed.' of '.count($probes).' domains failed their handshake; see certificate_issuance_attempts');
        }

        return $namedFailed ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<TlsProbe> */
    private function one(TlsProber $prober, string $host): array
    {
        // No organisation is current in a command, and the host may be anyone's.
        $domain = app(OrganisationContext::class)->acrossAllOrganisations(
            static fn (): ?Domain => Domain::query()->where('host', $host)->first(),
        );

        if ($domain === null) {
            $this->components->error('No domain row for '.$host.'.');

            return [];
        }

        return [$prober->probe($domain)];
    }
}
