<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Unsafe;

use App\Unsafe\UnsafeMode;
use App\Unsafe\UnsafeModes;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §20.4's registry, and §8.22.11's exit criterion for it.
 *
 * > "Every entry in the unsafe-modes registry produces its documented banner,
 * > audit event and `doctor` finding."
 *
 * 🛑 Each of those three is tested by WALKING THE REGISTRY, not by naming the
 * flags. A test that lists them is a second registry: it passes while a
 * new hatch added later has no banner, no event and no finding, which is the
 * exact failure §8.22.11's "one registry" exists to remove. The only test here
 * that spells the flags out is the one asserting the registry holds §20.4's
 * four and nothing else.
 */
final class UnsafeModesTest extends TestCase
{
    use DatabaseTransactions;

    private UnsafeModes $modes;

    protected function setUp(): void
    {
        parent::setUp();

        $this->modes = app(UnsafeModes::class);
    }

    protected function tearDown(): void
    {
        foreach (UnsafeMode::cases() as $mode) {
            config()->set($mode->configKey(), false);
        }

        parent::tearDown();
    }

    /**
     * The set is §20.4's, by name, in one place. `DOCUP_ALLOW_RAW_HTML_BRANDING`
     * was withdrawn with the raw head HTML it opened (§8.14.8, RM-660).
     */
    public function test_the_registry_holds_the_four_flags_of_the_specification(): void
    {
        $this->assertSame(
            [
                'DOCUP_UNSAFE_SINGLE_ORIGIN',
                'DOCUP_ACKNOWLEDGE_UNSANDBOXED',
                'DOCUP_DANGEROUSLY_ALLOW_UNLISTED_AUTH_TYPES',
                'DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES',
            ],
            array_map(
                static fn (UnsafeMode $mode): string => $mode->variable(),
                $this->modes->all(),
            ),
        );
    }

    /** §8.22.11: each entry declares what it disables or force-degrades. */
    public function test_every_entry_declares_what_it_costs(): void
    {
        foreach ($this->modes->all() as $mode) {
            $this->assertNotSame([], $mode->disables(), $mode->variable().' declares no cost');

            foreach ($mode->disables() as $statement) {
                $this->assertNotSame('', trim($statement));
            }

            $this->assertStringContainsString('docup.unsafe.', $mode->configKey());
            $this->assertStringStartsWith('unsafe_mode.', $mode->auditAction());
        }
    }

    /**
     * 🛑 A banner is a SENTENCE about the installation, never a variable name.
     *
     * "DOCUP_ACKNOWLEDGE_UNSANDBOXED is set" is the banner this guards
     * against: it tells a reader which variable somebody typed, and nothing
     * about what is now true of the site they are looking at.
     */
    public function test_every_banner_is_a_sentence_and_not_a_flag_name(): void
    {
        foreach ($this->modes->all() as $mode) {
            $banner = $mode->banner();

            $this->assertStringNotContainsString('DOCUP_', $banner, $mode->variable().' names itself');
            $this->assertStringEndsWith('.', $banner);
            $this->assertGreaterThan(80, strlen($banner), $mode->variable().'\'s banner says too little');
        }
    }

    /** §8.22.11's "dashboard banner", for every entry, driven from the registry. */
    public function test_every_open_mode_produces_its_banner(): void
    {
        foreach ($this->modes->all() as $mode) {
            config()->set($mode->configKey(), true);

            $this->assertContains(
                $mode->banner(),
                $this->modes->banners(),
                $mode->variable().' is open and shows no banner',
            );

            config()->set($mode->configKey(), false);

            $this->assertNotContains($mode->banner(), $this->modes->banners());
        }
    }

    /**
     * §8.22.11's "`doctor` finding", for every entry.
     *
     * One `doctor` run per mode, because `Illuminate\Console\Application`
     * caches command instances and a second in-process run appends to the
     * first run's results.
     */
    public function test_every_open_mode_produces_its_own_doctor_finding(): void
    {
        foreach ($this->modes->all() as $mode) {
            config()->set($mode->configKey(), true);

            $findings = $this->doctorFindings();

            $matching = array_values(array_filter(
                $findings,
                static fn (array $finding): bool => $finding['check'] === 'Unsafe mode: '.$mode->variable(),
            ));

            $this->assertCount(1, $matching, $mode->variable().' produced no doctor finding');
            $this->assertSame('warn', $matching[0]['status']);
            $this->assertSame($mode->doctorDetail(), $matching[0]['detail']);
            $this->assertSame('SPEC 20.4', $matching[0]['ref']);

            config()->set($mode->configKey(), false);
        }
    }

    /**
     * 🛑 §20.4's "every flip is audited", for every entry.
     *
     * And the audit chain still verifies afterwards, which is the half that
     * would catch an event written with a malformed payload or outside the
     * chain: §8.22.1 hashes each event over the one before it, so an event this
     * registry writes incorrectly breaks verification for everything after it.
     */
    public function test_every_mode_records_an_audit_event_when_it_opens(): void
    {
        foreach ($this->modes->all() as $mode) {
            config()->set($mode->configKey(), true);

            $recorded = $this->modes->announce();

            // `assertContains`, not `assertSame`: closing the previous mode
            // is itself a change, so the same reconciliation legitimately
            // records the one that just closed as well.
            $this->assertContains(
                $mode->auditAction().'.enabled',
                array_column($recorded, 'event'),
                $mode->variable().' opened without an audit event',
            );

            $this->assertSame('enabled', $this->modes->lastRecordedState($mode));

            // Announcing again changes nothing: this is reconciliation, not a
            // heartbeat, and an hourly heartbeat would bury the flips.
            $this->assertSame([], $this->modes->announce());

            config()->set($mode->configKey(), false);
        }

        $this->assertSame(0, Artisan::call('docup:audit:verify'), Artisan::output());
    }

    /** Closing a mode is audited too, or the log would show only openings. */
    public function test_closing_a_mode_is_audited(): void
    {
        $mode = UnsafeMode::AllowUnlistedAuthTypes;

        config()->set($mode->configKey(), true);
        $this->modes->announce();

        config()->set($mode->configKey(), false);
        $recorded = $this->modes->announce();

        $this->assertSame([$mode->auditAction().'.disabled'], array_column($recorded, 'event'));
        $this->assertSame('disabled', $this->modes->lastRecordedState($mode));
    }

    /**
     * A closed mode that has never been open is not audited.
     *
     * Four `unsafe_mode.*.disabled` rows on a fresh install would say that
     * nothing happened four times, and a log is read by grepping it.
     */
    public function test_a_mode_that_was_never_open_is_not_audited(): void
    {
        $before = (int) DB::scalar('SELECT COUNT(*) FROM `audit_events`');

        $this->assertSame([], $this->modes->announce());
        $this->assertSame($before, (int) DB::scalar('SELECT COUNT(*) FROM `audit_events`'));
    }

    /**
     * 🛑 THE fail-open this registry exists to close.
     *
     * `env('DOCUP_ALLOW_RAW_HTML_BRANDING', false)` with `=no` in the `.env`
     * returned the STRING "no", because Laravel's `Env` casts `true`, `false`,
     * `empty` and `null` and passes everything else through. `(bool) "no"` is
     * TRUE, so the most natural way an operator could write "off" opened a
     * documented code-execution hatch. That flag is withdrawn (RM-660); the
     * defect belongs to every flag, so the case is held on another.
     */
    public function test_a_negative_string_closes_the_hatch(): void
    {
        $mode = UnsafeMode::AllowUnlistedAuthTypes;

        foreach (['no', 'off', 'false', '0', 'disabled', '', 'NO'] as $value) {
            config()->set($mode->configKey(), $value);

            $this->assertFalse($mode->isOn(), $value.' opened '.$mode->variable());
            $this->assertFalse($mode->isUnreadable(), $value.' is a recognised no');
        }
    }

    /** And the other half: an ordinary affirmative opens it. */
    public function test_an_affirmative_string_opens_the_hatch(): void
    {
        $mode = UnsafeMode::AllowUnlistedAuthTypes;

        foreach (['1', 'true', 'yes', 'on', 'enabled', 'TRUE', ' true '] as $value) {
            config()->set($mode->configKey(), $value);

            $this->assertTrue($mode->isOn(), $value.' did not open '.$mode->variable());
            $this->assertFalse($mode->isUnreadable());
        }
    }

    /**
     * 🛑 A value that is neither is read as CLOSED and reported, not guessed.
     *
     * Closed is the safe direction and it is also not what the operator asked
     * for, so silence would leave a misunderstanding about a security
     * hatch sitting in the `.env` indefinitely. `doctor` fails on it.
     */
    public function test_an_unreadable_value_is_closed_and_fails_doctor(): void
    {
        $mode = UnsafeMode::AllowUnlistedAuthTypes;

        config()->set($mode->configKey(), 'maybe');

        $this->assertFalse($mode->isOn());
        $this->assertTrue($mode->isUnreadable());
        $this->assertSame([$mode], $this->modes->unreadable());

        $findings = $this->doctorFindings();

        $matching = array_values(array_filter(
            $findings,
            static fn (array $f): bool => $f['check'] === 'Unsafe mode: '.$mode->variable(),
        ));

        $this->assertCount(1, $matching);
        $this->assertSame('fail', $matching[0]['status']);
        $this->assertStringContainsString('read as CLOSED', $matching[0]['detail']);
    }

    /** `docup:unsafe:report` is a report, not a gate — except on nonsense. */
    public function test_the_report_passes_with_a_hatch_open_and_fails_on_nonsense(): void
    {
        config()->set(UnsafeMode::SingleOrigin->configKey(), true);

        $this->assertSame(0, Artisan::call('docup:unsafe:report'));
        $output = Artisan::output();

        $this->assertStringContainsString('DOCUP_UNSAFE_SINGLE_ORIGIN', $output);
        $this->assertStringContainsString(UnsafeMode::SingleOrigin->banner(), $output);

        config()->set(UnsafeMode::SingleOrigin->configKey(), 'perhaps');

        $this->assertSame(1, Artisan::call('docup:unsafe:report'));
        $this->assertStringContainsString('neither a yes', Artisan::output());
    }

    /** All four, closed, is a single pass rather than four quiet rows. */
    public function test_a_clean_installation_reports_one_pass(): void
    {
        $findings = $this->doctorFindings();

        $unsafe = array_values(array_filter(
            $findings,
            static fn (array $f): bool => str_starts_with($f['check'], 'Unsafe mode'),
        ));

        $this->assertCount(1, $unsafe);
        $this->assertSame('pass', $unsafe[0]['status']);
        $this->assertStringContainsString('all 4', $unsafe[0]['detail']);
    }

    /** @return list<array{status: string, check: string, detail: string, ref: string}> */
    private function doctorFindings(): array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{status: string, check: string, detail: string, ref: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        return $results;
    }
}
