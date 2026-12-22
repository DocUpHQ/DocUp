<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Console\Doctor\NamesOnThisNetwork;
use App\Domains\AgreeingResolvers;
use App\Domains\Outcome;

/**
 * The doctor's "DnsWildcard" check (SPEC 8.1.9).
 */
final class DnsWildcardCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        /*
         * The two zones a wildcard is actually for. `app` is one host and
         * `assets` is one host, so neither needs one; listing them would make
         * two thirds of this check noise.
         */
        foreach (['docs' => true, 'preview' => false] as $key => $required) {
            $origin = config('docup.origins.'.$key);

            if (! is_string($origin) || $origin === '') {
                continue;
            }

            $host = parse_url(str_contains($origin, '//') ? $origin : '//'.$origin, PHP_URL_HOST);
            $apex = strtolower(trim(is_string($host) ? $host : $origin, '.'));
            $label = ucfirst($key).' DNS wildcard';

            if ($apex === '') {
                continue;
            }

            /*
             * 🛑 `*.localhost` resolves to the loopback by convention on every
             * platform the development compose file targets, and the shipped
             * defaults are `*.localhost` names. Reporting a missing wildcard
             * record for them would make `doctor` red on a correct first-run
             * installation, which is the one moment §4.3/8 says decides
             * everything.
             */
            if ($apex === 'localhost' || str_ends_with($apex, '.localhost')) {
                $report->pass(
                    $label,
                    "{$apex} is a .localhost name; every label under it resolves to the loopback by convention, so no record is needed.",
                    'SPEC 8.1.9',
                );

                continue;
            }

            $resolvers = config('domains.resolvers');

            if (! is_array($resolvers) || $resolvers === []) {
                $report->warn(
                    $label,
                    "cannot check: no DNS-over-HTTPS resolvers are configured, so nothing can ask whether *.{$apex} exists. Set DOCUP_DNS_RESOLVERS.",
                    'SPEC 8.1.9',
                );

                continue;
            }

            // A name nobody created. Random per run, so a cached answer from a
            // previous run cannot make a missing wildcard look present.
            $probe = 'docup-doctor-'.bin2hex(random_bytes(6)).'.'.$apex;

            try {
                /*
                 * Through the container, so a test can substitute the pair
                 * without reaching into the DoH client. The binding below
                 * defaults to `fromConfig()`, which stays the one place the
                 * resolver list is built (§8.10.7 needs the verifier and the
                 * issuance endpoint asking the same resolvers, and two places
                 * reading `domains.resolvers` is two places that can disagree).
                 */
                $answer = app(AgreeingResolvers::class)->addresses($probe);
            } catch (\Throwable $caught) {
                $report->warn($label, 'cannot check: '.$caught->getMessage(), 'SPEC 8.1.9');

                continue;
            }

            if ($answer->outcome === Outcome::Answered && $answer->values !== []) {
                $report->pass(
                    $label,
                    "*.{$apex} answers for a name nobody created (".implode(', ', array_slice($answer->values, 0, 4)).').',
                    'SPEC 8.1.9',
                );

                continue;
            }

            /*
             * 🛑 Only ONE of the three outcomes is proof, and only proof may be
             * a failure. `Answered` with an empty set is the realistic
             * misconfiguration — the zone exists, the apex has records, and a
             * random label under it has no address — and it is the one this
             * check is for. `Unresolvable` and `Disagreed` mean a resolver had
             * a bad minute or a change is half propagated, which are not facts
             * about this installation at all. Failing on them would make
             * `doctor` red for somebody else's outage, and a report that goes
             * red for things the operator cannot fix is one they learn to
             * ignore — including the time it is right.
             */
            if ($answer->outcome !== Outcome::Answered) {
                $report->warn(
                    $label,
                    $answer->outcome === Outcome::Unresolvable
                        ? "cannot confirm `*.{$apex}`: fewer than two resolvers answered for a random label under it."
                        : "cannot confirm `*.{$apex}`: the configured resolvers disagree about a random label under it, which is what a half-propagated change looks like.",
                    'SPEC 8.1.9',
                );

                continue;
            }

            /*
             * The resolvers answered with addresses, and every one was
             * refused as private, link-local or reserved (§8.10.6, RM-125).
             * That is not a missing wildcard, and saying so would send the
             * operator to fix a record that exists. It is an internal
             * ingress nobody declared.
             */
            if (array_filter($answer->observed, static fn (?array $raw): bool => $raw !== null && $raw !== []) !== []) {
                $report->warn(
                    $label,
                    "*.{$apex} answers only with private, link-local or reserved addresses, which are not counted as an answer. If that is this installation's ingress, declare it in DOCUP_INGRESS_ADDRESSES.",
                    'SPEC 8.10.6',
                );

                continue;
            }

            // The same random label, so a record for the apex alone cannot answer for the wildcard here either.
            if (app(NamesOnThisNetwork::class)->report($report, $label, $probe, '*.'.$apex)) {
                continue;
            }

            $detail = "no wildcard record: a random label under {$apex} resolves to nothing";

            if ($required) {
                $report->fail(
                    $label,
                    $detail.'. Every project created under this apex is unreachable at DNS until `*.'.$apex.'` exists.',
                    'SPEC 8.1.9',
                );

                continue;
            }

            $report->warn(
                $label,
                $detail.'. Pull-request previews will not resolve until `*.'.$apex.'` exists.',
                'SPEC 8.1.9',
            );
        }
    }
}
