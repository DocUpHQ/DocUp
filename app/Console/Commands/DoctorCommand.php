<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Doctor\Checks\AnalyticsCheck;
use App\Console\Doctor\Checks\ApplicationKeyCheck;
use App\Console\Doctor\Checks\ArgonCheck;
use App\Console\Doctor\Checks\AssetHostCheck;
use App\Console\Doctor\Checks\AuditAnchorDigestCheck;
use App\Console\Doctor\Checks\AuditAppendOnlyCheck;
use App\Console\Doctor\Checks\AuditKeyCheck;
use App\Console\Doctor\Checks\AuditPrincipalCheck;
use App\Console\Doctor\Checks\BuildImagePinningCheck;
use App\Console\Doctor\Checks\BuildSandboxCheck;
use App\Console\Doctor\Checks\ClockSkewCheck;
use App\Console\Doctor\Checks\CompiledAssetsCheck;
use App\Console\Doctor\Checks\ContainmentCheck;
use App\Console\Doctor\Checks\DashboardDnsCheck;
use App\Console\Doctor\Checks\DatabaseCheck;
use App\Console\Doctor\Checks\DatabaseCredentialsCheck;
use App\Console\Doctor\Checks\DatabaseTransportCheck;
use App\Console\Doctor\Checks\DebugModeCheck;
use App\Console\Doctor\Checks\DevelopmentServicesCheck;
use App\Console\Doctor\Checks\DnsWildcardCheck;
use App\Console\Doctor\Checks\EnforcementTierCheck;
use App\Console\Doctor\Checks\FeatureFlagsCheck;
use App\Console\Doctor\Checks\ForwardedClientsCheck;
use App\Console\Doctor\Checks\HstsCheck;
use App\Console\Doctor\Checks\InstallationOwnerCheck;
use App\Console\Doctor\Checks\MailCheck;
use App\Console\Doctor\Checks\MaintenanceWindowCheck;
use App\Console\Doctor\Checks\MetricsEndpointCheck;
use App\Console\Doctor\Checks\MetricsStoreCheck;
use App\Console\Doctor\Checks\OriginsCheck;
use App\Console\Doctor\Checks\PartitionsCheck;
use App\Console\Doctor\Checks\SearchCheck;
use App\Console\Doctor\Checks\SeparationOfDutyCheck;
use App\Console\Doctor\Checks\SharedOriginCheck;
use App\Console\Doctor\Checks\TelemetryCheck;
use App\Console\Doctor\Checks\ThirdPartyDriversCheck;
use App\Console\Doctor\Checks\TlsIssuanceCheck;
use App\Console\Doctor\Checks\UnsafeModesCheck;
use App\Console\Doctor\Checks\WildcardCertificateCheck;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Console\Command;

/**
 * `docup:doctor` - the pre-flight and misconfiguration check (SPEC 8.1.9).
 *
 * The specification's reasoning is that an enterprise self-host product is
 * judged in its first ten minutes, and that the failures which lose an
 * evaluator are configuration failures the application could have detected and
 * explained. So every check here reports what is wrong, why it matters, and the
 * section that says so - never just a red cross.
 *
 * SPEC 8.1.9 lists the full set of checks. One listed there and not yet
 * implemented is reported as PENDING rather than silently absent, so the gap
 * is visible instead of assumed covered.
 *
 * Each check is its own class in App\Console\Doctor\Checks, behind
 * {@see DoctorCheck}, and this command runs them in {@see self::CHECKS}'s
 * order and prints what they found. A class per check (Q-08), so that no check
 * has to be read or tested together with the other thirty-four.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'docup:doctor {--json : Machine-readable output}';

    protected $description = 'Check this installation for misconfiguration (SPEC 8.1.9)';

    /**
     * The checks, in the order their rows print.
     *
     * The order is the one the rows printed in when each check was a method
     * of this command, so an operator's saved output still lines up with a
     * new run row for row.
     *
     * @var list<class-string<DoctorCheck>>
     */
    private const array CHECKS = [
        ApplicationKeyCheck::class,
        OriginsCheck::class,
        DashboardDnsCheck::class,
        DnsWildcardCheck::class,
        ClockSkewCheck::class,
        UnsafeModesCheck::class,
        DebugModeCheck::class,
        ForwardedClientsCheck::class,
        FeatureFlagsCheck::class,
        TelemetryCheck::class,
        DatabaseCheck::class,
        DatabaseTransportCheck::class,
        DatabaseCredentialsCheck::class,
        HstsCheck::class,
        SharedOriginCheck::class,
        ArgonCheck::class,
        InstallationOwnerCheck::class,
        SeparationOfDutyCheck::class,
        ThirdPartyDriversCheck::class,
        DevelopmentServicesCheck::class,
        MailCheck::class,
        AuditKeyCheck::class,
        PartitionsCheck::class,
        MaintenanceWindowCheck::class,
        MetricsEndpointCheck::class,
        MetricsStoreCheck::class,
        AuditAppendOnlyCheck::class,
        AuditPrincipalCheck::class,
        AuditAnchorDigestCheck::class,
        BuildSandboxCheck::class,
        BuildImagePinningCheck::class,
        EnforcementTierCheck::class,
        ContainmentCheck::class,
        TlsIssuanceCheck::class,
        WildcardCertificateCheck::class,
        AssetHostCheck::class,
        SearchCheck::class,
        AnalyticsCheck::class,
        CompiledAssetsCheck::class,
    ];

    /**
     * Runs every check, then prints the findings as a table or as JSON.
     *
     * @return int `self::FAILURE` when any check failed, `self::SUCCESS` otherwise
     */
    public function handle(): int
    {
        /*
         * A report per run, not a property. Artisan constructs a command once
         * per process and reuses the object, so findings kept on it would carry
         * the first run's failures into the second, which a test that runs doctor
         * before and after hardening the database account catches.
         */
        $report = new DoctorReport;

        foreach (self::CHECKS as $check) {
            $this->laravel->make($check)->run($report);
        }

        $this->notePending();

        if ($this->option('json')) {
            $this->line((string) json_encode($report->results(), JSON_PRETTY_PRINT));
        } else {
            $this->render($report->results());
        }

        return $report->hasFailures() ? self::FAILURE : self::SUCCESS;
    }

    private function notePending(): void
    {
        /*
         * 🛑 §8.1.9's DNS wildcard is not pending: `DnsWildcardCheck` above
         * resolves a random label under each
         * wildcard zone — a name only a wildcard record can answer for.
         * Kept off this list rather than left beside the real check, for
         * the reason the two notes below give: a "pending" line next to a
         * working check is how an operator concludes the working one is about
         * something else.
         *
         * §8.1.9's list is now complete. This method is kept because the next
         * phase to defer a check needs somewhere honest to say so, and
         * deleting it would make the next deferral invisible.
         */
        /*
         * 🛑 The §8.12.22 containment probe is not pending: it is
         * `deploy/containment-self-test.sh`, and `ContainmentCheck` above reports its
         * verdict. Kept off this list rather than left
         * beside the real check, because an entry that says "arrives with the
         * authorisation kernel" next to a check from the authorisation kernel is
         * how an operator concludes the real one is something else.
         */
        /*
         * 🛑 §8.16.1's threshold is not pending: `SearchCheck` above reports the
         * measured section count against it. Kept off this list rather than left
         * beside the real
         * check, for the reason the §8.12.22 note gives one entry up — a
         * "pending" line next to a working check is how an operator concludes
         * the working one is about something else.
         */
    }

    /**
     * The findings as the operator reads them: one row per check, and the
     * detail beneath every row that did not pass.
     *
     * @param  list<array{status: string, check: string, detail: string, ref: string}>  $results
     */
    private function render(array $results): void
    {
        $icons = ['pass' => '<fg=green>  ok  </>', 'warn' => '<fg=yellow> warn </>', 'fail' => '<fg=red> FAIL </>', 'pending' => '<fg=gray>  --  </>'];

        $this->newLine();
        $this->line('  <options=bold>DocUp doctor</>');
        $this->newLine();

        foreach ($results as $result) {
            $this->line(sprintf(
                '  %s  %-34s %s',
                $icons[$result['status']],
                $result['check'],
                "<fg=gray>{$result['ref']}</>",
            ));

            if ($result['status'] !== 'pass') {
                $this->line('          <fg=gray>'.wordwrap($result['detail'], 96, "\n          ").'</>');
            }
        }

        $this->newLine();

        $counts = array_count_values(array_column($results, 'status'));

        $this->line(sprintf(
            '  %d ok, %d warnings, %d failures, %d pending',
            $counts['pass'] ?? 0,
            $counts['warn'] ?? 0,
            $counts['fail'] ?? 0,
            $counts['pending'] ?? 0,
        ));
        $this->newLine();
    }
}
