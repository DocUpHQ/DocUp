<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Builds\Runner\Spool;
use App\Builds\Sandbox\EgressAllowlist;
use App\Builds\Sandbox\SandboxPolicy;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;

/**
 * The doctor's "Build sandbox" check (SPEC 8.1.7).
 */
final class BuildSandboxCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $policy = SandboxPolicy::fromConfig();

        if (! $policy->buildsEnabled) {
            $report->pass(
                'Build sandbox',
                'building is off: no repository code runs on this installation, and compose.yaml gives '
                .'nothing control of Docker. Documentation arrives by upload. The operator guide\'s '
                .'"Building from repositories" says what turning it on allows',
                'SPEC 8.1.7',
            );

            return;
        }

        /*
         * A failure rather than a warning in production, because that is
         * what §8.5.11 makes it: the application refuses to boot. Reporting
         * it as a warning here would describe an installation that will not
         * start as merely imperfect.
         */
        if ($policy->isolation === null) {
            $report->fail(
                'Build isolation declaration',
                'DOCUP_BUILD_ISOLATION is unset. Production boot is refused without it, because '
                .'builds execute code from the repositories you connect and the choice of what '
                .'separates that code from this host is not one DocUp makes for you. Set gvisor '
                .'(recommended) or runc.',
                'SPEC 8.5.11',
            );
        } elseif ($policy->isolation === 'runc') {
            $report->warn(
                'Build isolation declaration',
                'hardened runc: builds share this host kernel. gVisor (runsc) is the documented '
                .'production recommendation; runc is supported and is the default for '
                .'compatibility reasons, not security ones.',
                'SPEC 8.5.11',
            );
        } else {
            $report->pass('Build isolation declaration', $policy->isolation, 'SPEC 8.5.11');
        }

        if ($policy->egress->isUnrestricted()) {
            $report->warn(
                'Build egress',
                'unrestricted: builds can reach any address this host can. The §8.5.9 allowlist '
                .'and the nftables backstop are both off.',
                'SPEC 8.5.9',
            );
        } else {
            $allowlist = EgressAllowlist::load();

            if ($allowlist->isEmpty()) {
                $report->fail(
                    'Build egress allowlist',
                    'no hosts could be read from '.$allowlist->path.'. The proxy refuses to start on '
                    .'an unreadable allowlist, so builds have no network at all - including the '
                    .'fetcher, which cannot reach a git host.',
                    'SPEC 8.5.9',
                );
            } else {
                $report->pass(
                    'Build egress allowlist',
                    count($allowlist->hosts).' hosts',
                    'SPEC 8.5.9',
                );
            }
        }

        /*
         * 🛑 Read from the spool, because this process has no runtime
         * socket and cannot run the self-test itself (§8.5.13). A missing
         * verdict is reported as missing rather than as unknown: no runner
         * has started since this spool existed, so nothing has checked.
         */
        $verdict = app(Spool::class)->readSelfTest();

        if ($verdict === null) {
            $report->fail(
                'Build network isolation self-test',
                'no verdict in the spool. The runner writes one at start-up (§8.5.12); if the '
                .'runner is running and this is empty, it is not sharing this spool directory.',
                'SPEC 8.5.12',
            );
        } elseif (! $verdict['passed']) {
            $report->fail('Build network isolation self-test', $verdict['summary'], 'SPEC 8.5.12');
        } else {
            $report->pass(
                'Build network isolation self-test',
                'passed '.(int) ((time() - $verdict['at']) / 60).' minutes ago',
                'SPEC 8.5.12',
            );
        }
    }
}
