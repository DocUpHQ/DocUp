<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Models\AcmeAccount;
use App\Models\Certificate;
use App\Tls\CertificateSourceKind;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * 🛑 Renews the certificates DocUp obtained over ACME itself (§8.10.14,
 * RM-609).
 *
 * The operator guide said DocUp obtains **and renews** them; nothing renewed
 * them. An air-gapped installation that pointed DocUp at its own step-ca
 * issued once, and when the certificates expired the edge fell back to a
 * directory it could not reach and the sites went down. The proxy renews
 * what it obtained on demand; this renews the rest.
 *
 * Each due certificate goes through `docup:tls:certificate`, so a renewal
 * spends the same budget, is stopped by the same breaker and tells the
 * owners the same way as an issuance an operator ran. Two thirds of a
 * certificate's life is the usual renewal point, and it leaves 21 days at
 * the 64-day lifetime config/tls.php describes.
 */
final class TlsRenewCommand extends Command
{
    protected $signature = 'docup:tls:renew
        {--dry-run : List the certificates that are due and renew none}';

    protected $description = 'Renew certificates DocUp obtained over ACME once two thirds of their life has passed';

    /**
     * Renew each due certificate, and fail if any renewal failed.
     *
     * @return int the command's exit status
     */
    public function handle(OrganisationContext $context): int
    {
        $due = $context->acrossAllOrganisations(fn (): Collection => $this->due(Carbon::now()));

        if ($due->isEmpty()) {
            $this->components->info('No certificate DocUp obtained is due for renewal.');

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($due as [$host, $account]) {
            if ($this->option('dry-run') === true) {
                $this->line('due: '.$host.' (account '.$account.')');

                continue;
            }

            $status = $this->call('docup:tls:certificate', ['host' => $host, '--source' => 'acme', '--account' => $account]);
            $failed += $status === self::SUCCESS ? 0 : 1;
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Active ACME certificates for a customer domain, past two thirds of
     * their life, with the label of the account that ordered them.
     *
     * @return Collection<int, array{0: string, 1: string}>
     */
    private function due(Carbon $now): Collection
    {
        $accounts = AcmeAccount::query()->pluck('label', 'id');

        return Certificate::query()
            ->where('state', 'active')
            ->whereIn('source', [CertificateSourceKind::PublicAcme->value, CertificateSourceKind::InternalAcme->value])
            ->whereNotNull('domain_id')
            ->whereNotNull('acme_account_id')
            ->get()
            ->filter(static function (Certificate $certificate) use ($now): bool {
                $life = $certificate->not_after->getTimestamp() - $certificate->not_before->getTimestamp();

                return $now->getTimestamp() >= $certificate->not_before->getTimestamp() + intdiv($life * 2, 3);
            })
            ->map(static function (Certificate $certificate) use ($accounts): ?array {
                $label = $accounts->get((string) $certificate->acme_account_id);

                return is_string($label) ? [$certificate->host, $label] : null;
            })
            ->filter()
            ->values();
    }
}
