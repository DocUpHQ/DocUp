<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor;

use App\Domains\AgreeingResolvers;
use App\Egress\AddressClass;
use App\Egress\DnsResolver;
use App\Egress\IpAddressClassifier;

/**
 * A hostname that only this network's own DNS knows (§8.1.9, RM-391).
 *
 * An organisation that opens DocUp only inside its network keeps the records on
 * its own DNS server. The public resolvers the DNS checks ask know nothing of
 * them, so both checks failed for ever on an installation where everything
 * works, and a report that is always red hides the next real failure.
 *
 * 🛑 **For `doctor`'s wording and nothing else.** Domain proof and certificate
 * issuance go on asking {@see AgreeingResolvers} alone: one resolver, chosen by
 * whoever runs this network, is what §8.10.7 exists to not believe.
 */
final readonly class NamesOnThisNetwork
{
    /** @param  DnsResolver  $resolver  the resolver this server itself uses */
    public function __construct(private DnsResolver $resolver) {}

    /**
     * Report on a name the public resolvers have no address for, when this
     * network has one.
     *
     * 🛑 Only addresses of a private network count, or ones the operator has
     * declared. A public address that the public resolvers do not know is a
     * record that has not spread yet, or a provider that answers every unknown
     * name with an address of its own, and either is still a failure.
     *
     * A warning and not a pass until the address is declared, because the same
     * answer is what an operator sees who created the record in the wrong
     * place. Declaring it is how they say which of the two it is.
     *
     * @param  string  $name  the name to look up
     * @param  string  $shown  how the report spells it: `*.docs.example.com` for a random label
     * @return bool whether a row was recorded, so the caller stops there
     */
    public function report(DoctorReport $report, string $label, string $name, string $shown): bool
    {
        $addresses = $this->resolver->resolve($name)->addresses;

        if ($addresses === []) {
            return false;
        }

        $declared = AgreeingResolvers::declaredIngress();
        $undeclared = array_diff($addresses, $declared);
        $classifier = new IpAddressClassifier;

        foreach ($undeclared as $address) {
            if (! in_array($classifier->classify($address), [AddressClass::Private, AddressClass::UniqueLocal], true)) {
                return false;
            }
        }

        $listed = implode(', ', array_slice($addresses, 0, 4));

        if ($undeclared === []) {
            $report->pass(
                $label,
                "{$shown} resolves on this network to the declared ingress ({$listed}), and not on the internet.",
                'SPEC 8.1.9',
            );

            return true;
        }

        $report->warn(
            $label,
            "{$shown} resolves on this network ({$listed}) and not on the internet. If DocUp is only for this network, set DOCUP_INGRESS_ADDRESSES to that address. If it is not, create the record in public DNS.",
            'SPEC 8.1.9',
        );

        return true;
    }
}
