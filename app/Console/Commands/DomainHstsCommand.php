<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Domains\DomainRefused;
use App\Domains\Domains;
use App\Domains\Hostname;
use App\Models\Domain;
use Illuminate\Console\Command;

/**
 * Set a custom domain's HSTS policy (§8.10.19, RM-598).
 *
 * The write path doctor's HSTS warning points to. Nothing could set a policy
 * but SQL, so the check that refuses `includeSubDomains` on a shared apex, or
 * over another tenant's hostname, never ran.
 */
final class DomainHstsCommand extends Command
{
    /** @var string */
    protected $signature = 'docup:domains:hsts
        {host : The custom domain}
        {--max-age= : Seconds browsers keep to HTTPS; 31536000 is a year}
        {--include-subdomains : Every hostname beneath this one too; refused where another tenant has one}
        {--preload : Ask to be preloaded into browsers; needs --include-subdomains}
        {--off : Turn HSTS off for this domain}
        {--json : Machine-readable output}';

    /** @var string */
    protected $description = "Set a custom domain's HSTS policy (§8.10.19)";

    /** Set the policy, or explain why it was refused. */
    public function handle(Domains $domains, OrganisationContext $context): int
    {
        $host = Hostname::normalise((string) $this->argument('host'));
        $domain = $context->acrossAllOrganisations(static fn (): ?Domain => Domain::query()->where('host', $host)->first());

        if (! $domain instanceof Domain) {
            $this->error('No custom domain is called '.$host.'.');

            return self::FAILURE;
        }

        $maxAge = $this->option('max-age');

        if (! $this->option('off') && (! is_string($maxAge) || ! ctype_digit($maxAge))) {
            $this->error('Give --max-age in seconds, or --off.');

            return self::FAILURE;
        }

        try {
            $context->acrossAllOrganisations(fn () => $domains->setHsts(
                $domain,
                $this->option('off') ? null : (int) $maxAge,
                (bool) $this->option('include-subdomains'),
                (bool) $this->option('preload'),
            ));
        } catch (DomainRefused $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }

        $header = $domain->hsts_max_age === null ? 'off' : 'max-age='.$domain->hsts_max_age
            .($domain->hsts_include_subdomains ? '; includeSubDomains' : '')
            .($domain->hsts_preload ? '; preload' : '');

        if ($this->option('json') === true) {
            $this->line((string) json_encode(['host' => $host, 'hsts' => $header], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info($host.': '.$header);

        return self::SUCCESS;
    }
}
