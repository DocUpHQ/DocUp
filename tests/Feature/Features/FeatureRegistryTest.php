<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Features;

use App\Auth\OrganisationContext;
use App\Features\Exceptions\FeatureDelegated;
use App\Features\Exceptions\FeatureNotScoped;
use App\Features\Exceptions\FeatureRegistryInvalid;
use App\Features\Feature;
use App\Features\Features;
use App\Features\FeatureScope;
use App\Models\Organisation;
use App\Support\Uuid;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.22.10's feature-flag registry.
 *
 * > "The system MUST support feature flags through a simple
 * > configuration-driven registry scoped to installation, organisation and
 * > project, auditing every flip, with the invariant that 🛑 no security
 * > control sits behind a flag that defaults open."
 *
 * 🛑 The invariant is the test that matters, and it is tested by DECLARING a
 * violation and asserting the registry refuses it — not by reading the shipped
 * declarations and finding them fine. A test of the shipped set passes while
 * the rule is unenforced, and the rule is what the next flag will meet.
 */
final class FeatureRegistryTest extends TestCase
{
    use DatabaseTransactions;

    private Features $features;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->features = app(Features::class);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** 🛑 The invariant, as the shipped declarations meet it. */
    public function test_no_shipped_security_flag_defaults_open(): void
    {
        $this->features->assertRegistryIsSound();

        foreach ($this->features->rows() as $row) {
            if (! $row['security']) {
                continue;
            }

            $this->assertNotNull(
                $row['open'],
                $row['flag'].' is declared a security control and does not say which way open is',
            );

            $this->assertNotSame(
                $row['open'],
                $row['default'],
                $row['flag'].' defaults to its open value',
            );
        }
    }

    /**
     * 🛑 And the invariant as a RULE: a declaration that breaks it is refused.
     *
     * Telemetry is the shape that makes the check meaningful. The protection
     * is "DocUp phones nobody", so the open value is `true`; flipping the
     * default to `true` is the one-character edit §8.22.10 is about.
     */
    public function test_a_security_flag_that_defaults_open_is_refused(): void
    {
        config()->set('features.flags.telemetry.default', true);

        $this->expectException(FeatureRegistryInvalid::class);
        $this->expectExceptionMessageMatches('/defaults? .*open|OPEN/');

        $this->features->enabled(Feature::Telemetry);
    }

    /**
     * A security flag that does not say which way open is cannot be checked,
     * so it is refused too.
     *
     * Without this the invariant would be opt-out: delete the `open` key and
     * the rule stops applying to that flag.
     */
    public function test_a_security_flag_with_no_open_declaration_is_refused(): void
    {
        config()->set('features.flags.telemetry.open', null);

        $this->expectException(FeatureRegistryInvalid::class);

        $this->features->enabled(Feature::Telemetry);
    }

    /** The shipped default: telemetry is off, which is §8.22.12's own word. */
    public function test_telemetry_is_off_by_default(): void
    {
        $this->assertFalse($this->features->enabled(Feature::Telemetry));
        $this->assertFalse($this->features->enabled(Feature::AdvisoryCheck));
    }

    /** 🛑 The strict parse, for the same reason §20.4's registry has one. */
    public function test_a_nonsense_environment_value_falls_to_the_declared_default(): void
    {
        $this->assertTrue(Features::affirmative('yes', false));
        $this->assertTrue(Features::affirmative('1', false));
        $this->assertFalse(Features::affirmative('no', true));
        $this->assertFalse(Features::affirmative('off', true));

        // Neither: the DECLARED default, which for a security flag is the safe
        // value. `(bool) "maybe"` would be true.
        $this->assertFalse(Features::affirmative('maybe', false));
        $this->assertTrue(Features::affirmative('maybe', true));
    }

    /**
     * The installation value comes from the CONFIGURED value, read strictly.
     *
     * 🛑 Through `config()`, never `env()`: under `config:cache` an `env()`
     * read in `app/` returns null in every process but the one that built the
     * cache, so an operator who turned telemetry on would silently have it
     * off. This asserts the read path, which is the part a refactor breaks
     * without failing anything else.
     */
    public function test_the_installation_value_is_read_from_configuration(): void
    {
        // Pairs rather than a keyed array: PHP casts `true` and `'1'` to the
        // same array key, which is exactly the loose comparison this registry
        // exists to avoid.
        $cases = [[true, true], ['yes', true], ['1', true], ['no', false], ['off', false]];

        foreach ($cases as [$configured, $expected]) {
            config()->set('docup.telemetry.enabled', $configured);

            // The resolver caches per request, so a test that edits
            // configuration mid-request has to drop that cache — the same
            // call a queue worker makes between jobs.
            $this->features->flush();

            $this->assertSame(
                $expected,
                $this->features->enabled(Feature::Telemetry),
                var_export($configured, true).' resolved wrongly',
            );
        }

        // Neither a yes nor a no: the declared default, which is off.
        config()->set('docup.telemetry.enabled', 'sometimes');
        $this->features->flush();

        $this->assertFalse($this->features->enabled(Feature::Telemetry));
    }

    /** Resolution order: project, then organisation, then the installation. */
    public function test_a_narrower_scope_wins(): void
    {
        // A flag with all three scopes, declared for this test: the shipped
        // set has no three-scope flag yet, and the mechanism §8.22.10 asks for
        // is tested here rather than waiting for one.
        config()->set('features.flags.telemetry.scopes', ['installation', 'organisation', 'project']);

        $organisation = Uuid::v7();
        $project = Uuid::v7();

        $this->assertFalse($this->features->enabled(Feature::Telemetry, $organisation, $project));

        $this->features->set(Feature::Telemetry, FeatureScope::Organisation, $organisation, true);

        $this->assertTrue($this->features->enabled(Feature::Telemetry, $organisation, $project));

        $this->features->set(Feature::Telemetry, FeatureScope::Project, $project, false);

        $this->assertFalse(
            $this->features->enabled(Feature::Telemetry, $organisation, $project),
            'the project override did not beat its organisation',
        );

        // And clearing the project override restores the organisation's.
        $this->features->set(Feature::Telemetry, FeatureScope::Project, $project, null);

        $this->assertTrue($this->features->enabled(Feature::Telemetry, $organisation, $project));
    }

    /** 🛑 "auditing every flip" — and the chain still verifies afterwards. */
    public function test_every_flip_is_audited(): void
    {
        config()->set('features.flags.telemetry.scopes', ['installation', 'organisation']);

        $organisation = Organisation::query()->create([
            'name' => 'Flag Fixture',
            'slug' => 'flags-'.bin2hex(random_bytes(4)),
        ]);

        $this->features->set(Feature::Telemetry, FeatureScope::Organisation, $organisation->id, true);
        $this->features->set(Feature::Telemetry, FeatureScope::Organisation, $organisation->id, false);
        $this->features->set(Feature::Telemetry, FeatureScope::Organisation, $organisation->id, null);

        /** @var list<object{action: string}> $events */
        $events = DB::select(
            'SELECT `action` FROM `audit_events`
              WHERE `chain_key` = ? AND `action` LIKE ?
              ORDER BY `sequence` ASC',
            [$organisation->id, 'feature_flag.%'],
        );

        $this->assertSame(
            [
                'feature_flag.telemetry.enabled',
                'feature_flag.telemetry.disabled',
                'feature_flag.telemetry.cleared',
            ],
            array_map(static fn (object $event): string => $event->action, $events),
        );

        $this->assertSame(0, Artisan::call('docup:audit:verify'), Artisan::output());
    }

    /**
     * Setting the value it already has is not a flip.
     *
     * Otherwise "every flip is audited" becomes "every save is audited", and
     * a settings page that writes on submit fills the log with rows saying
     * nothing changed.
     */
    public function test_setting_the_same_value_records_nothing(): void
    {
        config()->set('features.flags.telemetry.scopes', ['installation', 'organisation']);

        $organisation = Uuid::v7();

        $this->features->set(Feature::Telemetry, FeatureScope::Organisation, $organisation, true);

        $before = (int) DB::scalar('SELECT COUNT(*) FROM `audit_events`');

        $this->features->set(Feature::Telemetry, FeatureScope::Organisation, $organisation, true);

        $this->assertSame($before, (int) DB::scalar('SELECT COUNT(*) FROM `audit_events`'));
    }

    /** A scope the flag does not declare is refused, not written and ignored. */
    public function test_an_undeclared_scope_is_refused(): void
    {
        $this->expectException(FeatureNotScoped::class);
        $this->expectExceptionMessageMatches('/declares no project scope/');

        $this->features->set(Feature::Telemetry, FeatureScope::Project, Uuid::v7(), true);
    }

    /** Installation scope is the environment's, and `set()` says so. */
    public function test_installation_scope_cannot_be_written_as_a_row(): void
    {
        $this->expectException(FeatureNotScoped::class);
        $this->expectExceptionMessageMatches('/lives in the environment/');

        $this->features->set(Feature::Telemetry, FeatureScope::Installation, null, true);
    }

    /**
     * 🛑 A delegated flag refuses to answer rather than becoming a second
     * source of truth for a privacy decision.
     */
    public function test_a_delegated_flag_names_its_owner(): void
    {
        $this->expectException(FeatureDelegated::class);
        $this->expectExceptionMessageMatches('/AnalyticsGate/');

        $this->features->enabled(Feature::Analytics);
    }

    /** Every declared flag appears in the report, with its declaration. */
    public function test_the_report_covers_every_flag(): void
    {
        $rows = $this->features->rows();

        $this->assertCount(count(Feature::cases()), $rows);

        foreach ($rows as $row) {
            $this->assertNotSame('', $row['describes']);
            $this->assertNotSame([], $row['scopes']);
        }
    }

    /** `doctor` reports the registry, and fails on an unsound one. */
    public function test_doctor_fails_on_an_unsound_registry(): void
    {
        config()->set('features.flags.advisory_check.default', true);

        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{status: string, check: string, detail: string, ref: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $matching = array_values(array_filter(
            $results,
            static fn (array $finding): bool => $finding['check'] === 'Feature flag registry',
        ));

        $this->assertCount(1, $matching);
        $this->assertSame('fail', $matching[0]['status']);
        $this->assertSame('SPEC 8.22.10', $matching[0]['ref']);
    }

    /**
     * 🛑 A flag set in `.env` is audited when its value changes, once. Only
     * {@see Features::set()} audited, and these flags never pass through it, so
     * turning telemetry on wrote nothing (RM-805, B34-3).
     */
    public function test_a_flag_set_in_the_environment_is_audited_when_it_changes(): void
    {
        $count = static fn (string $action): int => DB::table('audit_events')->whereNull('organisation_id')->where('action', $action)->count();
        $enabled = $count('feature_flag.telemetry.enabled');
        $disabled = $count('feature_flag.telemetry.disabled');

        config()->set('docup.telemetry.enabled', true);
        $this->assertContains('feature_flag.telemetry.enabled', $this->features->recordInstallationValues());
        $this->assertSame($enabled + 1, $count('feature_flag.telemetry.enabled'));

        // Unchanged: nothing written.
        $this->assertNotContains('feature_flag.telemetry.enabled', $this->features->recordInstallationValues());
        $this->assertSame($enabled + 1, $count('feature_flag.telemetry.enabled'));

        config()->set('docup.telemetry.enabled', false);
        $this->assertContains('feature_flag.telemetry.disabled', $this->features->recordInstallationValues());
        $this->assertSame($disabled + 1, $count('feature_flag.telemetry.disabled'));
    }

    /** The scheduler runs it (RM-805, B34-3). */
    public function test_the_scheduler_records_the_flags(): void
    {
        $names = array_map(
            static fn (Event $event): string => (string) $event->description,
            $this->app->make(Schedule::class)->events(),
        );

        $this->assertContains('docup:features:record', $names);
    }
}
