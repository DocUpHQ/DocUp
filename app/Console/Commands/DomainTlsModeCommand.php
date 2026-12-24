<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Domains\Domains;
use App\Domains\Hostname;
use App\Models\Domain;
use App\Tls\CertificateRefused;
use Illuminate\Console\Command;

/**
 * Set a custom domain's TLS mode (§8.10.21, RM-749).
 *
 * The write path the TLS guide and the incident runbook name for a domain
 * whose HTTPS ends at a load balancer or CDN in front of DocUp. Nothing could
 * set it but SQL, so the refusal of a non-public project never ran.
 */
final class DomainTlsModeCommand extends Command
{
    /** @var string */
    protected $signature = 'docup:domains:tls-mode
        {host : The custom domain}
        {mode : managed, where DocUp terminates TLS, or passthrough, where a device in front of it does}
        {--json : Machine-readable output}';

    /** @var string */
    protected $description = "Set where a custom domain's TLS ends (§8.10.21)";

    /** Set the mode, or explain why it was refused. */
    public function handle(Domains $domains, OrganisationContext $context): int
    {
        $host = Hostname::normalise((string) $this->argument('host'));
        $mode = (string) $this->argument('mode');

        if (! in_array($mode, ['managed', 'passthrough'], true)) {
            $this->error('The mode is managed or passthrough.');

            return self::INVALID;
        }

        $domain = $context->acrossAllOrganisations(static fn (): ?Domain => Domain::query()->where('host', $host)->first());

        if (! $domain instanceof Domain) {
            $this->error('No custom domain is called '.$host.'.');

            return self::FAILURE;
        }

        try {
            $context->acrossAllOrganisations(fn () => $domains->setTlsMode($domain, $mode));
        } catch (CertificateRefused $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json') === true) {
            $this->line((string) json_encode(['host' => $host, 'tls_mode' => $mode], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info($host.': '.$mode);

        return self::SUCCESS;
    }
}
