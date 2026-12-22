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
 * The dashboard's own hostname resolves (SPEC 8.1.8's DNS pre-flight).
 *
 * The wildcard check covers the two zones that need a wildcard. The dashboard
 * is one host, so it needs one record, and nothing else asked for it: an
 * installation whose dashboard name resolved to nothing installed cleanly and
 * reported healthy, and the first sign of trouble was nobody being able to
 * sign in (RM-37).
 *
 * The outcomes are read as {@see DnsWildcardCheck} reads them, for the reason
 * it gives: only an answer with no address, from this network's own resolver
 * as well (RM-391), is proof of a missing record. A
 * resolver that did not answer, or two that disagree, are not facts about this
 * installation, and a failure for them would be red for somebody else's
 * outage.
 */
final class DashboardDnsCheck implements DoctorCheck
{
    /** The label the installer and `doctor` both print. */
    public const string LABEL = 'Dashboard DNS';

    /**
     * Ask the agreeing resolvers for the dashboard host's addresses.
     *
     * Never throws: a resolver failure is recorded as a warning.
     */
    public function run(DoctorReport $report): void
    {
        $origin = config('docup.origins.app');

        if (! is_string($origin) || trim($origin) === '') {
            // OriginsCheck fails an unset origin and says which variable to set; a second row would repeat it.
            return;
        }

        $parsed = parse_url(str_contains($origin, '//') ? $origin : '//'.$origin, PHP_URL_HOST);
        $host = strtolower(trim(is_string($parsed) ? $parsed : $origin, '.'));

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            $report->pass(self::LABEL, "{$host} is a .localhost name and resolves to the loopback by convention.", 'SPEC 8.1.8');

            return;
        }

        $resolvers = config('domains.resolvers');

        if (! is_array($resolvers) || $resolvers === []) {
            $report->warn(self::LABEL, "cannot check {$host}: no DNS-over-HTTPS resolvers are configured. Set DOCUP_DNS_RESOLVERS.", 'SPEC 8.1.8');

            return;
        }

        try {
            // Through the container, as DnsWildcardCheck does, so the resolver list is built in one place.
            $answer = app(AgreeingResolvers::class)->addresses($host);
        } catch (\Throwable $caught) {
            $report->warn(self::LABEL, "cannot check {$host}: ".$caught->getMessage(), 'SPEC 8.1.8');

            return;
        }

        if ($answer->outcome === Outcome::Answered && $answer->values !== []) {
            $report->pass(self::LABEL, "{$host} resolves (".implode(', ', array_slice($answer->values, 0, 4)).').', 'SPEC 8.1.8');

            return;
        }

        if ($answer->outcome !== Outcome::Answered) {
            $report->warn(
                self::LABEL,
                $answer->outcome === Outcome::Unresolvable
                    ? "cannot confirm {$host}: fewer than two resolvers answered."
                    : "cannot confirm {$host}: the configured resolvers disagree, which is what a half-propagated change looks like.",
                'SPEC 8.1.8',
            );

            return;
        }

        // Addresses were returned and every one was private, link-local or reserved (§8.10.6): a record exists.
        if (array_filter($answer->observed, static fn (?array $raw): bool => $raw !== null && $raw !== []) !== []) {
            $report->warn(
                self::LABEL,
                "{$host} answers only with private, link-local or reserved addresses, which are not counted. If that is this installation's ingress, declare it in DOCUP_INGRESS_ADDRESSES.",
                'SPEC 8.10.6',
            );

            return;
        }

        if (app(NamesOnThisNetwork::class)->report($report, self::LABEL, $host, $host)) {
            return;
        }

        $report->fail(self::LABEL, "{$host} resolves to nothing: nobody can reach the dashboard until it has an A or AAAA record.", 'SPEC 8.1.8');
    }
}
