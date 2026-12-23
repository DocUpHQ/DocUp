<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Domains;

use App\Auth\OrganisationContext;
use App\Models\Domain;
use App\Models\DomainClaim;
use App\Notifications\DomainFailing;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.10.6's daily re-verification and its state machine.
 *
 * > "Verified domains MUST be re-verified daily with exponential backoff
 * > against at least two independent resolvers that must agree, SSRF-hardened,
 * > rejecting private and link-local answers. State MUST progress
 * > `verified → active → failing` (7-day grace, **warning at the first
 * > failure, not the twenty-ninth**) `→ suspended`."
 *
 * 🛑 **"Warning at the first failure, not the twenty-ninth"** is the clause
 * with teeth, and it is a statement about when a human finds out. A system
 * that warns on day 29 of a 30-day window has technically warned; the
 * operator has one day to notice an email, work out which DNS record
 * changed, and get a change through whatever process owns their zone. The
 * warning goes out on the first failed check, and the seven days that follow
 * are for fixing it rather than for discovering it.
 *
 * 🛑 **An unresolvable check moves nothing.** A DoH provider having a bad
 * hour is not evidence about anybody's DNS, and treating it as one would
 * start the seven-day clock on every domain in the installation at once.
 * {@see VerificationResult::isConclusive()} is that distinction and this is
 * the only caller that acts on it.
 */
final readonly class Reverification
{
    /** §8.10.6's grace between the first failure and suspension. */
    public const GRACE_DAYS = 7;

    /** The nominal interval; backoff lengthens it after a failure. */
    public const INTERVAL_HOURS = 24;

    /** How far backoff may push a recheck, so a domain is never abandoned. */
    public const MAX_BACKOFF_HOURS = 168;

    /**
     * How early an hourly run takes a domain (RM-596): one due a minute after
     * this run starts would otherwise wait for the next run, an hour late
     * every day.
     */
    private const LOOKAHEAD_MINUTES = 5;

    /** Batches one run takes at most: 50 of 500, well past §9.2's 2,000 domains. */
    private const MAX_BATCHES = 50;

    /**
     * @param  DomainVerifier  $verifier  the same check a domain's first proof passed
     * @param  OrganisationContext|null  $context  null for the container's; the
     *                                             sweep reads every organisation's
     *                                             domains
     */
    public function __construct(
        private DomainVerifier $verifier,
        private ?OrganisationContext $context = null,
    ) {}

    /**
     * Re-check every domain whose turn has come.
     *
     * @return array{checked: int, passed: int, failing: int, suspended: int, inconclusive: int}
     */
    public function run(?int $limit = null): array
    {
        $tally = ['checked' => 0, 'passed' => 0, 'failing' => 0, 'suspended' => 0, 'inconclusive' => 0];

        $context = $this->context ?? app(OrganisationContext::class);

        /*
         * 🛑 Due as of a few minutes from now, and every batch until none is
         * left (RM-596). Run daily at 04:00 and read at 04:00:01, a domain
         * checked at 04:00:02 was not yet due the next morning, so most were
         * checked every second day, a seven-day grace became ten, and no run
         * checked more than 500. Now the command runs hourly, so
         * `next_check_at` alone decides, and the one-hour retry is real.
         * A check always moves `next_check_at` past the cut-off, so each
         * domain is taken once.
         */
        $cutoff = now()->addMinutes(self::LOOKAHEAD_MINUTES);
        $batches = 0;

        do {
            /** @var list<Domain> $due */
            $due = $context->acrossAllOrganisations(static fn (): array => array_values(
                Domain::query()
                    ->whereIn('state', ['verified', 'active', 'failing'])
                    ->whereIn('kind', ['custom', 'apex'])
                    ->where(static fn ($query) => $query
                        ->whereNull('next_check_at')
                        ->orWhere('next_check_at', '<=', $cutoff))
                    ->orderByRaw('next_check_at IS NULL DESC')
                    ->orderBy('next_check_at')
                    ->limit($limit ?? 500)
                    ->get()
                    ->all(),
            ));

            foreach ($due as $domain) {
                $tally['checked']++;

                $outcome = $this->check($domain);
                $tally[$outcome]++;
            }
        } while ($due !== [] && $limit === null && ++$batches < self::MAX_BATCHES);

        return $tally;
    }

    /**
     * Re-check every verified parent claim whose day has come (RM-592,
     * §8.10.4, §8.10.6).
     *
     * 🛑 A claim stands in for the DNS of every host beneath it, and it was
     * proven once and never again: an organisation that once proved
     * `_docup-challenge.corp.com` kept binding hosts under corp.com long after
     * corp.com's owner removed the record, and the owner's own organisation
     * was refused the apex for good. Now a claim whose record has been gone
     * for longer than a domain's grace is revoked, so its hosts must prove
     * themselves by their own records, and the apex is free. An unanswered
     * lookup moves nothing, as for a domain.
     *
     * @return array{checked: int, revoked: int}
     */
    public function recheckClaims(): array
    {
        $tally = ['checked' => 0, 'revoked' => 0];
        $context = $this->context ?? app(OrganisationContext::class);

        /** @var list<DomainClaim> $due */
        $due = $context->acrossAllOrganisations(static fn (): array => array_values(
            DomainClaim::query()
                ->where('state', 'verified')
                ->where(static fn ($query) => $query
                    ->whereNull('last_checked_at')
                    ->orWhere('last_checked_at', '<=', now()->subHours(self::INTERVAL_HOURS)->addMinutes(self::LOOKAHEAD_MINUTES)))
                ->orderBy('last_checked_at')
                ->limit(self::MAX_BATCHES * 500)
                ->get()
                ->all(),
        ));

        foreach ($due as $claim) {
            $tally['checked']++;
            $present = $this->verifier->recheckClaim($claim);

            if ($present === true) {
                $claim->forceFill(['last_checked_at' => now()])->save();

                continue;
            }

            // Absent for longer than a domain's grace, counted from its last good check.
            if ($present === false && ($claim->last_checked_at === null || $claim->last_checked_at->lessThan(now()->subDays(self::GRACE_DAYS)))) {
                $context->acrossAllOrganisations(static fn () => app(Domains::class)->revokeClaim($claim));
                $tally['revoked']++;
            }
        }

        return $tally;
    }

    /**
     * One domain, one check, one transition.
     *
     * @return 'passed'|'failing'|'suspended'|'inconclusive'
     */
    public function check(Domain $domain): string
    {
        $result = $this->verifier->check($domain);

        // §8.22.4: the domain's new state and the ledger row that audits it
        // commit together. The DNS lookup above stays outside, so a slow
        // resolver never holds a transaction open.
        return DB::transaction(fn () => $this->apply($domain, $result));
    }

    /**
     * Write what one check found: the domain's new state, and a ledger row when the state changed.
     *
     * @return 'passed'|'failing'|'suspended'|'inconclusive'
     */
    private function apply(Domain $domain, VerificationResult $result): string
    {
        if ($result->passed) {
            $recovered = $domain->state === 'failing';

            $domain->forceFill([
                'state' => 'active',
                'verification_method' => $result->method->value,
                'last_checked_at' => now(),
                'check_failures' => 0,
                'failing_since' => null,
                'next_check_at' => now()->addHours(self::INTERVAL_HOURS),
            ])->save();

            if ($recovered) {
                (new DomainLedger)->record(
                    $domain->organisation_id,
                    $domain->id,
                    $domain->host,
                    'activated',
                    ['recovered' => true],
                );
            }

            return 'passed';
        }

        if (! $result->isConclusive()) {
            /*
             * 🛑 Nothing moves. The check is retried sooner than a daily
             * interval — a provider outage is usually minutes — but the
             * failure counter, the grace clock and the state are all left
             * exactly where they were.
             */
            $domain->forceFill([
                'last_checked_at' => now(),
                'next_check_at' => now()->addHour(),
            ])->save();

            return 'inconclusive';
        }

        return $this->fail($domain, $result);
    }

    /**
     * @return 'failing'|'suspended'
     */
    private function fail(Domain $domain, VerificationResult $result): string
    {
        $failures = $domain->check_failures + 1;
        $failingSince = $domain->failing_since ?? now();

        /*
         * 🛑 The warning goes out HERE, on the first failure, before any
         * state is decided. Putting it after the suspension branch would
         * send it only to the domains that had already run out of grace,
         * which is the twenty-ninth-day behaviour §8.10.6 names.
         */
        if ($domain->state !== 'failing') {
            $domain->forceFill([
                'state' => 'failing',
                'failing_since' => $failingSince,
            ])->save();

            (new DomainLedger)->record($domain->organisation_id, $domain->id, $domain->host, 'failing', [
                'detail' => $result->detail,
                'grace_until' => $failingSince->copy()->addDays(self::GRACE_DAYS)->toIso8601String(),
            ]);

            /*
             * Through {@see Notifications} rather than the notification's own
             * static `dispatch()`, which looked organisation owners up for
             * itself. {@see NotificationEvent::DomainVerificationFailing}
             * holds the audience now; the prose stays in {@see DomainFailing},
             * which carries the TXT record and the grace deadline.
             */
            app(Notifications::class)->dispatch(
                event: NotificationEvent::DomainVerificationFailing,
                organisationId: $domain->organisation_id,
                data: [
                    'domain' => $domain->host,
                    'host' => $domain->host,
                    'identifier' => $result->detail,
                ],
                message: new DomainFailing($domain, $result->detail),
            );
        }

        $graceUntil = $failingSince->copy()->addDays(self::GRACE_DAYS);
        $suspend = $graceUntil->isPast();
        $next = self::backoff($failures);

        /*
         * §8.18.1's domain.verification_expiring (RM-192): the last failed
         * check before suspension. It is the one whose next check falls at or
         * past the grace deadline while the one before it fell inside. That
         * crossing happens once per failing spell, about four days before
         * suspension on §8.10.6's schedule, so it is a second, dated warning
         * and not a repeat of the first.
         */
        $previous = $domain->next_check_at;

        if (! $suspend && $next->greaterThanOrEqualTo($graceUntil) && ($previous === null || $previous->lessThan($graceUntil))) {
            app(Notifications::class)->dispatch(
                event: NotificationEvent::DomainVerificationExpiring,
                organisationId: $domain->organisation_id,
                data: [
                    'domain' => $domain->host,
                    'host' => $domain->host,
                    'identifier' => $result->detail,
                ],
            );
        }

        $domain->forceFill([
            'state' => $suspend ? 'suspended' : 'failing',
            'suspended_at' => $suspend ? now() : null,
            'failing_since' => $failingSince,
            'last_checked_at' => now(),
            'check_failures' => $failures,
            'next_check_at' => $next,
        ])->save();

        if ($suspend) {
            (new DomainLedger)->record($domain->organisation_id, $domain->id, $domain->host, 'suspended', [
                'failing_since' => $failingSince->toIso8601String(),
            ]);

            return 'suspended';
        }

        return 'failing';
    }

    /**
     * §8.10.6's exponential backoff, capped.
     *
     * Capped because an uncapped exponential stops checking: after a dozen
     * failures the next check would be years away, and a domain whose DNS
     * was fixed would never be noticed. The cap means a recovered domain
     * comes back within a week at worst.
     */
    public static function backoff(int $failures): Carbon
    {
        $hours = min(self::MAX_BACKOFF_HOURS, (int) (self::INTERVAL_HOURS * 2 ** max(0, $failures - 1)));

        return now()->addHours($hours);
    }
}
