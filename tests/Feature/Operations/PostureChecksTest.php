<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Auth\OrganisationContext;
use App\Console\Doctor\Checks\DormantRedirectsCheck;
use App\Console\Doctor\Checks\MfaPostureCheck;
use App\Console\Doctor\Checks\RetentionClampCheck;
use App\Console\Doctor\Doctor;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Models\Organisation;
use App\Models\Project;
use App\Retention\Retention;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The three reports `.env.example` and config/ promised `docup:doctor` makes,
 * each in both its states (RM-780, B37-6).
 */
final class PostureChecksTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_three_checks_are_registered(): void
    {
        foreach ([MfaPostureCheck::class, RetentionClampCheck::class, DormantRedirectsCheck::class] as $check) {
            $this->assertContains($check, Doctor::CHECKS);
        }
    }

    /** §8.13.4: doctor recommends two-step sign-in, as the shipped default's reason says. */
    public function test_mfa_is_recommended_until_it_is_required(): void
    {
        config(['docup.mfa.required' => false]);
        Organisation::query()->create(['name' => 'Optional', 'slug' => 'optional-'.bin2hex(random_bytes(3))]);

        $optional = $this->checked(new MfaPostureCheck);
        $this->assertSame('warn', $optional['status']);
        $this->assertStringContainsString('DOCUP_MFA_REQUIRED=true', $optional['detail']);

        DB::table('organisations')->update(['mfa_required' => true]);
        $this->assertSame('pass', $this->checked(new MfaPostureCheck)['status'], 'every organisation requires it');

        DB::table('organisations')->update(['mfa_required' => false]);
        config(['docup.mfa.required' => true]);
        $this->assertSame('pass', $this->checked(new MfaPostureCheck)['status'], 'the installation requires it');
    }

    /** §8.22.8: a clamped retention setting is reported with the figure in force. */
    public function test_a_clamped_retention_setting_is_reported(): void
    {
        $this->assertSame('pass', $this->checked(new RetentionClampCheck(app(Retention::class)))['status']);

        config(['retention.classes.audit_events.days' => 30]);
        $clamped = $this->checked(new RetentionClampCheck(app(Retention::class)));

        $this->assertSame('warn', $clamped['status']);
        $this->assertStringContainsString('audit_events (DOCUP_AUDIT_RETENTION_DAYS) is kept 365 days', $clamped['detail']);
    }

    /** §8.11.4: regex rules switched off are counted, not forgotten. */
    public function test_dormant_regex_rules_are_counted_when_regex_is_off(): void
    {
        config(['redirects.regex_enabled' => true]);
        $this->assertSame('pass', $this->checked(new DormantRedirectsCheck)['status']);

        config(['redirects.regex_enabled' => false]);
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $organisation = Organisation::query()->create(['name' => 'Redirects', 'slug' => 'redirects-'.bin2hex(random_bytes(3))]);
        $context->for($organisation->id);
        $project = Project::query()->create(['slug' => 'guide-'.bin2hex(random_bytes(3)), 'name' => 'Guide']);
        $context->forget();

        DB::table('redirect_rules')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'position' => 1,
            'kind' => 'regex',
            'from_pattern' => '/old/(.*)',
            'to_target' => '/new/$1',
            'enabled' => true,
        ]);
        $enabled = DB::table('redirect_rules')->where('kind', 'regex')->where('enabled', true)->count();

        $result = $this->checked(new DormantRedirectsCheck);
        $this->assertSame('warn', $result['status']);
        $this->assertStringContainsString("{$enabled} regex rule(s)", $result['detail']);
    }

    /** @return array{status: string, check: string, detail: string, ref: string} */
    private function checked(DoctorCheck $check): array
    {
        $report = new DoctorReport;
        $check->run($report);

        return $report->results()[0];
    }
}
