<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Analytics\AnalyticsReports;
use App\Analytics\AnalyticsRetention;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Http\Controllers\Projects\AnalyticsController;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 🛑 §8.17.7's "surface both in the admin UI", and §8.17.5's threshold as an
 * operator sees it.
 *
 * The requirement is about a **page**, so these are assertions about a page.
 * {@see AnalyticsReports} can be unit-tested and would pass on an installation
 * where nothing rendered it — which is the gap §8.16.2's "in the product UI, not
 * only the documentation" names, and the same gap applies here.
 */
final class DashboardTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Analytics Co',
            'slug' => 'analytics-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'analytics-'.bin2hex(random_bytes(3)),
            'name' => 'Analytics Demo',
            'visibility' => 'public',
        ]);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 §17's exit criterion, from the page's own answer: analytics is off on
     * a fresh install.
     *
     * Asserted here as well as in `BeaconTest` because an operator's first
     * question is not "did it record" but "is it on", and the page is where
     * they look. Both switches are false and the installation switch is
     * reported alongside them.
     */
    public function test_a_fresh_project_reports_measurement_off_on_both_switches(): void
    {
        $props = $this->props($this->page());

        $this->assertFalse($props['settings']['analytics_enabled']);
        $this->assertFalse($props['settings']['broken_link_reports_enabled']);
        $this->assertFalse($props['settings']['installation_enabled'], 'off in config/analytics.php');

        /* The default consent mode is reported, and it is the strict one. */
        $this->assertSame('required', $props['settings']['consent_mode']);
    }

    /**
     * 🛑 §8.17.5's threshold is stated on the page, and the suppressed count
     * with it.
     *
     * A withheld list that does not say it is withheld reads as an empty one,
     * and the next thing an operator does is look for the setting that turns
     * the threshold off. So the number in force and the count suppressed are
     * both props — and the number in force is the clamped one.
     */
    public function test_the_page_states_the_threshold_in_force_and_what_it_withheld(): void
    {
        config()->set('analytics.k_anonymity', 1);

        $this->seedQueries();

        $props = $this->props($this->page());

        $this->assertSame(
            AnalyticsReports::MIN_K,
            $props['k_anonymity'],
            'a configured 1 is not a threshold; the floor is what the page reports',
        );

        /*
         * Two queries were seeded: one seen by six visitors and one seen by
         * two. Six clears a floor of five and two does not, so the page shows
         * one query and says one was withheld.
         */
        $this->assertCount(1, $props['queries']);
        $this->assertSame('install docup', $props['queries'][0]['query']);
        $this->assertSame(1, $props['suppressed_queries']);
    }

    /**
     * 🛑 The window offered is clamped to the retention in force.
     *
     * A 90-day window on an installation that keeps 7 days renders an
     * authoritative-looking zero for days whose rows were purged exactly as the
     * privacy notice promised — and "traffic collapsed in August" is a worse
     * answer than "we do not keep August".
     */
    public function test_the_window_cannot_reach_past_retention(): void
    {
        config()->set('retention.classes.page_views.days', 7);

        $props = $this->props($this->page(['days' => 90]));

        $this->assertSame([7], $props['window']['options']);
        $this->assertSame(7, $props['window']['days'], 'the request asked for 90 and got what exists');
        $this->assertSame(7, $props['window']['retention_days']);
    }

    /** And a retention above §20.3's ceiling is reported clamped, not honoured. */
    public function test_a_retention_above_the_ceiling_is_clamped_on_the_page(): void
    {
        config()->set('retention.classes.page_views.days', 3650);

        $props = $this->props($this->page());

        $this->assertSame(AnalyticsRetention::MAX_DAYS, $props['window']['retention_days']);
    }

    /**
     * 🛑 Both switches are written, and the change is audited in both
     * directions.
     *
     * §8.22 makes a configuration change an audit event, and this one more than
     * most: enabling measurement is the moment an operator takes on a
     * controller obligation and disabling it is the moment they stop. Both are
     * facts somebody may later have to establish about a date in the past.
     */
    public function test_turning_measurement_on_is_written_and_audited(): void
    {
        $response = $this->actingAs($this->administrator())->patch($this->url(), [
            'analytics_enabled' => true,
            'broken_link_reports_enabled' => true,
        ]);

        $response->assertRedirect();

        $this->project->refresh();

        $this->assertTrue($this->project->analytics_enabled);
        $this->assertTrue($this->project->broken_link_reports_enabled);

        $entry = DB::table('audit_events')
            ->where('action', 'project.analytics.changed')
            ->where('subject_id', $this->project->getRawOriginal('id'))
            ->orderByDesc('occurred_at')
            ->first();

        $this->assertNotNull($entry, '§8.22 records the change');

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $entry->payload, true, 16, JSON_THROW_ON_ERROR);

        $this->assertFalse($payload['from']['analytics_enabled']);
        $this->assertTrue($payload['to']['analytics_enabled']);

        /*
         * 🛑 The consent mode at the moment of the change, because "analytics
         * was on" and "analytics was on in `assumed` mode" are different facts
         * about the same date, and the second is the one that may have to be
         * established.
         */
        $this->assertSame('required', $payload['consent_mode']);
    }

    /**
     * 🛑 §8.22.4: no switch change survives a failed audit.
     *
     * The save and the audit row used to be two statements, so an audit
     * failure — the key unavailable, the chain lock not acquired, the process
     * stopped in between — left collection switched on with nothing recording
     * that anybody had done it. For a privacy switch that is precisely the
     * fact somebody may later have to establish, and retrying is no repair:
     * the second attempt reads columns that already hold the new values, so
     * its `from` state would show no change at all.
     *
     * The failure is injected by removing the audit key, which is the one the
     * finding named and a real operational state — an installation restored
     * without its `APP_KEY` escrow is in it.
     */
    public function test_a_failed_audit_rolls_back_the_switch(): void
    {
        config()->set('docup.audit.key', null);

        /* `assertNotTrue`, not `assertFalse`: a fresh project's column is null,
         * and what matters is "not switched on" rather than which falsy value
         * records that. */
        $this->assertNotTrue($this->project->analytics_enabled, 'the fixture starts off');

        try {
            $this->actingAs($this->administrator())->patch($this->url(), [
                'analytics_enabled' => true,
                'broken_link_reports_enabled' => true,
            ]);
        } catch (\Throwable) {
            /*
             * Whether the failure surfaces as a 500 or an exception is not
             * what is being asserted, and pinning it would make this a test of
             * the exception handler. What matters is the state left behind.
             */
        }

        $this->project->refresh();

        $this->assertNotTrue(
            $this->project->analytics_enabled,
            'measurement was switched on with no audit record of who did it',
        );

        $this->assertDatabaseMissing('audit_events', [
            'action' => 'project.analytics.changed',
        ]);
    }

    /**
     * 🛑 The capability is `project.update`, and an auditor is refused.
     *
     * {@see AnalyticsController} explains the asymmetry: an organisation
     * auditor holds `project.policy.simulate` — which is what the neighbouring
     * search settings page requires — and has no business reading what readers
     * searched for, even redacted and even k-anonymous. This test is the
     * difference between that being a decision and being a comment.
     */
    public function test_an_auditor_who_may_simulate_policy_may_not_read_reader_queries(): void
    {
        $auditor = $this->userWithRole(Role::OrgAuditor);

        /* 🛑 404 and not 403, per §8.2.2. */
        $this->actingAs($auditor)->get($this->url())->assertNotFound();
        $this->actingAs($auditor)->patch($this->url(), [
            'analytics_enabled' => true,
            'broken_link_reports_enabled' => false,
        ])->assertNotFound();

        $this->project->refresh();
        $this->assertFalse($this->project->analytics_enabled, 'and nothing was written');
    }

    /** Another tenant's project is not confirmed to exist (§8.2.2). */
    public function test_another_tenants_administrator_gets_a_404(): void
    {
        $other = Organisation::query()->create([
            'name' => 'Somebody Else',
            'slug' => 'other-'.bin2hex(random_bytes(4)),
        ]);

        $stranger = $this->userWithRole(Role::OrgAdmin, $other->id);

        $this->actingAs($stranger)->get($this->url())->assertNotFound();
    }

    /** An anonymous caller is sent to sign in rather than told anything. */
    public function test_an_anonymous_caller_is_not_served_the_page(): void
    {
        $this->get($this->url())->assertRedirect();
    }

    /* ------------------------------------------------------------------ */

    /**
     * Two redacted queries with known visitor counts, one either side of the
     * k-anonymity floor.
     */
    private function seedQueries(): void
    {
        $projectId = (string) $this->project->getRawOriginal('id');
        $today = now('UTC')->toDateString();

        foreach (['install docup' => 6, 'my own name' => 2] as $query => $visitors) {
            for ($i = 0; $i < $visitors; $i++) {
                DB::table('search_queries')->insert([
                    'id' => Uuid::v7(),
                    'project_id' => $projectId,
                    'day' => $today,
                    'query' => $query,
                    'visitor_hash' => hash('sha256', $query.':'.$i, true),
                    'searches' => 1,
                    'results_found' => 3,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @return TestResponse<Response>
     */
    private function page(array $query = []): TestResponse
    {
        $response = $this->actingAs($this->administrator())->get($this->url($query));

        $response->assertOk();

        return $response;
    }

    /** @param array<string, mixed> $query */
    private function url(array $query = []): string
    {
        $url = '/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.'/analytics';

        return $query === [] ? $url : $url.'?'.http_build_query($query);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function props(TestResponse $response): array
    {
        $page = $response->viewData('page');

        $this->assertIsArray($page);
        $this->assertIsArray($page['props']);

        return $page['props'];
    }

    private function administrator(): User
    {
        return $this->userWithRole(Role::OrgAdmin);
    }

    /**
     * 🛑 The URL `Pages/Projects/Show.vue` hard-codes must be the URL the
     * route answers on.
     *
     * §8.17.1 makes enabling measurement a controller obligation under
     * ePrivacy, and the switch for it was a page nothing navigated to until
     * this phase's review - the second time that has happened in this file's
     * history, which is why the template now carries a link and why this
     * asserts the link cannot rot.
     *
     * The template builds the href by string interpolation, so Laravel's own
     * route table is the only thing that can disagree with it. A rename of the
     * route - or a change to the `/o/{org}/projects/{project}` prefix - would
     * otherwise leave a link that 404s, with no test anywhere objecting. The
     * rendered DOM is not asserted because the Inertia pages have no
     * rendered-DOM harness; this asserts the half that can be.
     */
    public function test_the_navigation_url_the_project_page_hard_codes_is_the_route(): void
    {
        $expected = '/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.'/analytics';

        $this->assertSame(
            $expected,
            parse_url(route('organisations.projects.analytics', [
                'organisation' => $this->organisation->slug,
                'project' => $this->project->slug,
            ]), PHP_URL_PATH),
            'Pages/Projects/Show.vue interpolates this path; the route must still answer on it',
        );

        /* And it really is reachable, not merely named. */
        $this->actingAs($this->administrator())->get($expected)->assertOk();
    }

    private function userWithRole(Role $role, ?string $organisationId = null): User
    {
        $organisationId ??= $this->organisation->id;

        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisationId,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => 'organisation',
            'scope_id' => $organisationId,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
