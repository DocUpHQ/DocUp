<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor;

use App\Console\Doctor\Checks\AiCrawlerListCheck;
use App\Console\Doctor\Checks\AnalyticsCheck;
use App\Console\Doctor\Checks\ApplicationKeyCheck;
use App\Console\Doctor\Checks\ArgonCheck;
use App\Console\Doctor\Checks\ArtifactLinksCheck;
use App\Console\Doctor\Checks\AssetHostCheck;
use App\Console\Doctor\Checks\AuditAnchorDigestCheck;
use App\Console\Doctor\Checks\AuditAnchorFreshnessCheck;
use App\Console\Doctor\Checks\AuditAppendOnlyCheck;
use App\Console\Doctor\Checks\AuditKeyCheck;
use App\Console\Doctor\Checks\AuditPrincipalCheck;
use App\Console\Doctor\Checks\BuildImagePinningCheck;
use App\Console\Doctor\Checks\BuildSandboxCheck;
use App\Console\Doctor\Checks\CertificateChainCheck;
use App\Console\Doctor\Checks\ClockSkewCheck;
use App\Console\Doctor\Checks\CompiledAssetsCheck;
use App\Console\Doctor\Checks\ContainmentCheck;
use App\Console\Doctor\Checks\DashboardDnsCheck;
use App\Console\Doctor\Checks\DashboardUrlCheck;
use App\Console\Doctor\Checks\DatabaseCheck;
use App\Console\Doctor\Checks\DatabaseCredentialsCheck;
use App\Console\Doctor\Checks\DatabaseTransportCheck;
use App\Console\Doctor\Checks\DebugModeCheck;
use App\Console\Doctor\Checks\DevelopmentServicesCheck;
use App\Console\Doctor\Checks\DnsWildcardCheck;
use App\Console\Doctor\Checks\DormantRedirectsCheck;
use App\Console\Doctor\Checks\EnforcementTierCheck;
use App\Console\Doctor\Checks\ErrorReportingCheck;
use App\Console\Doctor\Checks\FeatureFlagsCheck;
use App\Console\Doctor\Checks\ForwardedClientsCheck;
use App\Console\Doctor\Checks\HstsCheck;
use App\Console\Doctor\Checks\InstallationOwnerCheck;
use App\Console\Doctor\Checks\MailCheck;
use App\Console\Doctor\Checks\MaintenanceWindowCheck;
use App\Console\Doctor\Checks\McpCheck;
use App\Console\Doctor\Checks\MetricsEndpointCheck;
use App\Console\Doctor\Checks\MetricsStoreCheck;
use App\Console\Doctor\Checks\MfaPostureCheck;
use App\Console\Doctor\Checks\OpenApiRenderersCheck;
use App\Console\Doctor\Checks\OriginsCheck;
use App\Console\Doctor\Checks\PartitionsCheck;
use App\Console\Doctor\Checks\RetentionClampCheck;
use App\Console\Doctor\Checks\ScheduleCheck;
use App\Console\Doctor\Checks\SearchCheck;
use App\Console\Doctor\Checks\SeparationOfDutyCheck;
use App\Console\Doctor\Checks\SharedOriginCheck;
use App\Console\Doctor\Checks\SignInMethodsCheck;
use App\Console\Doctor\Checks\TelemetryCheck;
use App\Console\Doctor\Checks\ThemeTokensCheck;
use App\Console\Doctor\Checks\ThirdPartyDriversCheck;
use App\Console\Doctor\Checks\TlsIssuanceCheck;
use App\Console\Doctor\Checks\UnsafeModesCheck;
use App\Console\Doctor\Checks\WildcardCertificateCheck;
use Illuminate\Contracts\Container\Container;

/**
 * §8.1.9's checks, run once, for whoever asks: `docup:doctor` in a terminal
 * and the dashboard's health page (RM-321).
 *
 * 🛑 One list for both. A health page that kept its own list would drift from
 * the command the operator guide tells people to run, and the first check
 * added to one and not the other would be a finding that one surface reports
 * and the other calls healthy.
 */
final class Doctor
{
    /**
     * The checks, in the order their rows print.
     *
     * The order is the one the rows printed in when each check was a method
     * of this command, so an operator's saved output still lines up with a
     * new run row for row.
     *
     * @var list<class-string<DoctorCheck>>
     */
    public const array CHECKS = [
        ApplicationKeyCheck::class,
        // First of the checks that read the database, so its own row says why the others failed (RM-644).
        DatabaseCheck::class,
        OriginsCheck::class,
        DashboardDnsCheck::class,
        DashboardUrlCheck::class,
        DnsWildcardCheck::class,
        ClockSkewCheck::class,
        UnsafeModesCheck::class,
        DebugModeCheck::class,
        ForwardedClientsCheck::class,
        FeatureFlagsCheck::class,
        TelemetryCheck::class,
        ErrorReportingCheck::class,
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
        AuditAnchorFreshnessCheck::class,
        BuildSandboxCheck::class,
        BuildImagePinningCheck::class,
        EnforcementTierCheck::class,
        ContainmentCheck::class,
        TlsIssuanceCheck::class,
        WildcardCertificateCheck::class,
        CertificateChainCheck::class,
        AssetHostCheck::class,
        ThemeTokensCheck::class,
        SearchCheck::class,
        OpenApiRenderersCheck::class,
        AiCrawlerListCheck::class,
        McpCheck::class,
        AnalyticsCheck::class,
        CompiledAssetsCheck::class,
        ArtifactLinksCheck::class,
        MfaPostureCheck::class,
        RetentionClampCheck::class,
        DormantRedirectsCheck::class,
        ScheduleCheck::class,
        SignInMethodsCheck::class,
    ];

    /** @param  Container  $container  builds each check with its dependencies */
    public function __construct(private readonly Container $container) {}

    /**
     * Runs every check, in {@see self::CHECKS}'s order.
     *
     * A report per call, not a property, for the reason `docup:doctor` gives:
     * a long-lived object that kept its findings would carry one run's failures
     * into the next.
     *
     * @return DoctorReport the rows, in the order they print
     */
    public function run(): DoctorReport
    {
        $report = new DoctorReport;

        foreach (self::CHECKS as $check) {
            /*
             * 🛑 A check that throws is a FAIL row, and the rest still run
             * (RM-644, §8.1.9). With the database down, the feature-flag check
             * threw, and doctor, the tool every guide sends an operator to,
             * printed a stack trace and none of its rows.
             */
            try {
                $this->container->make($check)->run($report);
            } catch (\Throwable $failure) {
                $report->fail(
                    class_basename($check),
                    'the check could not run: '.$failure::class.': '.mb_substr($failure->getMessage(), 0, 300),
                    'SPEC 8.1.9',
                );
            }
        }

        return $report;
    }
}
