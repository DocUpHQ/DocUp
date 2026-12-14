<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Domains;

use App\Egress\AddressClass;
use App\Egress\HardenedEgressClient;
use App\Egress\IpAddressClassifier;

/**
 * 🛑 §8.10.6's "two independent resolvers that must agree".
 *
 * The requirement is not redundancy. One resolver seeing a record another
 * does not is what a **partially propagated takeover** looks like: an
 * attacker who can influence one recursive resolver, or who publishes a
 * record and withdraws it, gets a verification pass from a single-resolver
 * check. So disagreement is a distinct outcome from failure, recorded as
 * such, and it never verifies.
 *
 * 🛑 It also never **fails** a domain that was already verified. §8.10.6's
 * state machine moves `active → failing` on a failed check, and treating a
 * resolver outage as a failed check would start a seven-day clock on every
 * domain in the installation the next time a DoH provider had a bad hour.
 * {@see Outcome::Unresolvable} is the answer for that, and the caller leaves
 * the state alone.
 */
final readonly class AgreeingResolvers
{
    /** @param  list<DnsRecords>  $resolvers */
    public function __construct(private array $resolvers) {}

    /**
     * The resolvers `config/domains.php` names.
     *
     * 🛑 One constructor for both callers. `DomainVerifier::fromConfig()` and
     * the permission endpoint both need this list, the second for §8.10.11's
     * live-DNS check, and two places that each
     * read `domains.resolvers` is two places that can end up asking
     * different resolvers — which would mean a hostname that verified
     * against one pair and was refused a certificate by another.
     */
    public static function fromConfig(): self
    {
        $configured = config('domains.resolvers');

        /** @var list<DnsRecords> $resolvers */
        $resolvers = [];

        foreach (is_array($configured) ? $configured : [] as $label => $endpoint) {
            if (is_string($label) && is_string($endpoint) && $endpoint !== '') {
                $resolvers[] = new DohRecords(app(HardenedEgressClient::class), $endpoint, $label);
            }
        }

        return new self($resolvers);
    }

    /**
     * The TXT values both resolvers agree on.
     *
     * Agreement is on the **set**, not the order: DNS does not promise an
     * order and two providers routinely return one rotated.
     */
    public function txt(string $name): ResolverAnswer
    {
        return $this->agree(
            static fn (DnsRecords $resolver): ?array => $resolver->txt($name),
        );
    }

    /** The CNAME target both resolvers agree on. */
    public function cname(string $name): ResolverAnswer
    {
        return $this->agree(static function (DnsRecords $resolver) use ($name): ?array {
            $target = $resolver->cname($name);

            return $target === null ? null : ($target === '' ? [] : [$target]);
        });
    }

    /**
     * The A and AAAA addresses both resolvers agree on (§8.10.11).
     *
     * 🛑 Agreement is required here for the reason it is required for a
     * proof, and the attack is the same one a step later: a hostname that
     * answers with the installation's ingress address to one resolver and
     * with somebody else's to another is a name in the middle of being
     * moved, and the thing not to do while that is true is obtain a
     * certificate for it.
     */
    public function addresses(string $name): ResolverAnswer
    {
        /*
         * 🛑 §8.10.6: "rejecting private and link-local answers" (RM-125).
         * Only a public address, or one the operator has declared as this
         * installation's ingress, counts as an answer. A name that answers
         * 10.0.0.5, 169.254.169.254 or ::1 is not "pointed here" because
         * the ingress happens to share a private network with it, and the
         * apex lookup that stands in for an undeclared ingress must not
         * adopt such an address either. An internal installation whose
         * ingress really is private says so in DOCUP_INGRESS_ADDRESSES.
         *
         * The resolvers' raw answers stay in `observed`, so a caller can
         * tell "no address" from "only addresses that were refused".
         */
        $classifier = new IpAddressClassifier;
        $declared = self::declaredIngress();

        return $this->agree(
            static fn (DnsRecords $resolver): ?array => $resolver->addresses($name),
            static fn (string $address): bool => in_array($address, $declared, true)
                || $classifier->classify($address) === AddressClass::Public,
        );
    }

    /**
     * The ingress addresses the operator declared, in canonical form.
     *
     * One reading of `domains.ingress_addresses`, for the filter above and
     * for §8.10.11's permission check, so that the address a host must
     * point at is never one the filter has already thrown away.
     *
     * @return list<string> as inet_ntop() spells them; malformed entries dropped
     */
    public static function declaredIngress(): array
    {
        $configured = config('domains.ingress_addresses');
        $addresses = [];

        foreach (is_array($configured) ? $configured : [] as $address) {
            if (! is_string($address)) {
                continue;
            }

            $packed = @inet_pton(trim($address));

            if ($packed === false) {
                continue;
            }

            $printable = inet_ntop($packed);

            if ($printable !== false) {
                $addresses[] = $printable;
            }
        }

        return $addresses;
    }

    /**
     * @param  callable(DnsRecords): (list<string>|null)  $ask
     * @param  (callable(string): bool)|null  $accept  which values count; `observed` keeps them all
     */
    private function agree(callable $ask, ?callable $accept = null): ResolverAnswer
    {
        $answers = [];
        $observed = [];

        foreach ($this->resolvers as $resolver) {
            $answer = $ask($resolver);

            $observed[$resolver->name()] = $answer;

            if ($answer === null) {
                continue;
            }

            // sort() reindexes, so the filter's gaps in the keys do not survive it.
            $sorted = $accept === null ? $answer : array_filter($answer, $accept);
            sort($sorted, SORT_STRING);
            $answers[] = $sorted;
        }

        if (count($answers) < 2) {
            /*
             * 🛑 Fewer than two usable answers is not a failed proof. §8.10.6
             * asks for two resolvers that agree; one resolver agreeing with
             * itself is the single-resolver check the requirement exists to
             * replace, so it is reported as unresolvable and the caller
             * leaves the domain's state where it was.
             */
            return new ResolverAnswer(Outcome::Unresolvable, [], $observed);
        }

        $first = $answers[0];

        foreach ($answers as $answer) {
            if ($answer !== $first) {
                return new ResolverAnswer(Outcome::Disagreed, [], $observed);
            }
        }

        return new ResolverAnswer(Outcome::Answered, $first, $observed);
    }
}
