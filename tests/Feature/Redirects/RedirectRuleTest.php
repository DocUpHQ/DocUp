<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Redirects;

use App\Audit\Exceptions\AuditKeyMissing;
use App\Auth\OrganisationContext;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Redirects\RedirectEngine;
use App\Redirects\RedirectKind;
use App\Redirects\RedirectRefused;
use App\Redirects\RedirectRejection;
use App\Redirects\Redirects;
use App\Redirects\RedirectSet;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.11.2's save-time refusals, §8.11.3's cycle detection, and §17's
 * performance criterion.
 *
 * > "A 1,000-redirect project resolves in **one query** under 10 ms. An
 * > A→B→A cycle is rejected at save time; a runtime chain exceeding the hop
 * > cap 404s."
 */
final class RedirectRuleTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private Redirects $redirects;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Hosted Co',
            'slug' => 'hosted-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'manual-'.bin2hex(random_bytes(3)),
            'name' => 'Manual',
            'visibility' => 'public',
        ]);

        $this->redirects = new Redirects;
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** 🛑 §8.11.3: "An A→B→A cycle is rejected at save time." */
    /**
     * 🛑 RM-45 (B-22, §8.8.10): the redirect quota is the configured one, default
     * 200, held under the 500 ceiling. The setting used to be read by nothing.
     */
    public function test_the_redirect_quota_is_the_configured_one(): void
    {
        $this->assertSame(200, Redirects::ruleLimit(), "§8.8.10's default");

        config()->set('artifacts.quotas.redirects_per_project', 100000);
        $this->assertSame(Redirects::MAX_RULES_PER_PROJECT, Redirects::ruleLimit(), 'the ceiling holds');

        config()->set('artifacts.quotas.redirects_per_project', 2);
        $this->redirects->create($this->project, RedirectKind::Exact, '/q1.html', '/one.html');
        $this->redirects->create($this->project, RedirectKind::Exact, '/q2.html', '/two.html');

        try {
            $this->redirects->create($this->project, RedirectKind::Exact, '/q3.html', '/three.html');
            $this->fail('a rule past the quota was saved');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::TooManyRules, $refused->rejection);
            $this->assertStringContainsString('2 rules', $refused->getMessage());
        }
    }

    public function test_a_two_rule_cycle_is_rejected_at_save_time(): void
    {
        // §9.4's `redirect-001`: a two-hop cycle, detectable on the literal
        // rule graph - which is the easy half of §8.11.3.
        $this->assertSame('reject-at-save', AbuseCorpus::expect('redirect-001'));

        $this->redirects->create($this->project, RedirectKind::Exact, '/a.html', '/b.html');

        try {
            $this->redirects->create($this->project, RedirectKind::Exact, '/b.html', '/a.html');
            $this->fail('the cycle was accepted');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::CycleDetected, $refused->rejection);

            /*
             * The message names the cycle, because an operator looking at a
             * form needs to know which of their rules closed the loop —
             * "cycle detected" with no path is a refusal they cannot act
             * on.
             */
            $this->assertStringContainsString('/b.html → /a.html → /b.html', $refused->getMessage());
        }

        $this->assertSame(1, DB::table('redirect_rules')->where('project_id', $this->project->id)->count());
    }

    /** And a longer one: A→B→C→A. */
    public function test_a_three_rule_cycle_is_rejected(): void
    {
        // §9.4's `redirect-002`: three hops, so the detector has to walk the
        // graph rather than compare a pair.
        $this->assertSame('reject-at-save', AbuseCorpus::expect('redirect-002'));

        $this->redirects->create($this->project, RedirectKind::Exact, '/a.html', '/b.html');
        $this->redirects->create($this->project, RedirectKind::Exact, '/b.html', '/c.html');

        $this->expectException(RedirectRefused::class);

        $this->redirects->create($this->project, RedirectKind::Exact, '/c.html', '/a.html');
    }

    /** A rule pointing at itself is the degenerate cycle, named separately. */
    public function test_a_self_redirect_is_rejected(): void
    {
        try {
            $this->redirects->create($this->project, RedirectKind::Exact, '/a.html', '/a.html');
            $this->fail('accepted');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::SelfRedirect, $refused->rejection);
        }
    }

    /**
     * 🛑 §8.11.3's runtime half: "a runtime chain exceeding the hop cap
     * 404s".
     *
     * A chain across **different** templated rules is a loop no graph over
     * literals can see — the save-time detector drops templated edges on
     * purpose, because `/b/:splat` is not a path. This is the case the hop cap
     * exists for, and five rules in a line is longer than the cap.
     *
     * 🛑 **AMENDED IN PLACE (2026-12-07) — this test used to assert
     * the cap against ONE rule, and that was the defect rather than the
     * behaviour.** It stood up `/loop/:splat` → `/loop/x/:splat` and asserted
     * a 404 on the grounds that every target matches the pattern again. It
     * does — but only because the engine re-fed its own output through the
     * same rule, and `/api/:splat` → `/api/v1/:splat` is structurally
     * identical and is the commonest section move there is. It is also the
     * shape Read the Docs' own documentation gives as the recipe for
     * redirecting a directory, so a cap that refused it would break the most
     * ordinary redirect in an imported project. Each rule fires at most once
     * per request (§8.11.3, amended), so the cap is
     * asserted against what it is for — a chain somebody wrote across several
     * rules.
     */
    public function test_a_runtime_chain_past_the_hop_cap_matches_nothing(): void
    {
        // §9.4's `redirect-003`: a self-referential wildcard is NOT detectable
        // at save time, so the runtime hop cap is the only thing that stops
        // it. A save-time-only defence would have let this one through.
        $this->assertSame('404-after-hop-cap', AbuseCorpus::expect('redirect-003'));

        $engine = new RedirectEngine;

        $rules = [];

        /*
         * Five distinct rules in a line: `/a1/x` → `/a2/x` → … → `/a6/x`.
         * No rule repeats, so fire-once does not stop it; no path repeats, so
         * the revisit check does not either. Only the cap does.
         */
        for ($step = 1; $step <= 5; $step++) {
            $rules[] = [
                'id' => 'r'.$step,
                'position' => $step,
                'kind' => 'prefix',
                'forced' => false,
                'from' => '/a'.$step.'/:splat',
                'to' => '/a'.($step + 1).'/:splat',
                'status' => 301,
            ];
        }

        $set = new RedirectSet($rules, regexEnabled: true);

        $this->assertNull(
            $engine->follow($set, '/a1/page.html'),
            '🛑 a chain past the cap must match nothing, so the caller 404s',
        );

        /*
         * 🛑 Three rules resolve, not four, and the arithmetic is worth
         * stating because it is easy to read the cap as "four rewrites". The
         * loop needs one pass in which **nothing** matches to settle, so
         * `MAX_HOPS` of 4 buys three rewrites and a confirming pass. A fourth
         * matching rule exhausts the cap with a rule still matching, which
         * §8.11.3 answers with a 404 rather than serving the hop.
         */
        $this->assertSame(
            '/a4/page.html',
            $engine->follow(new RedirectSet(array_slice($rules, 0, 3), regexEnabled: true), '/a1/page.html')?->to,
        );
    }

    /**
     * 🛑 §8.11.3 as amended in Phase 34: a rule fires at most once per request.
     *
     * `/api/:splat` → `/api/v1/:splat` is "we versioned the API docs". Its
     * target falls under its own pattern, so re-feeding the result through the
     * same rule produced `/api/v1/v1/v1/…` and then, at the hop cap, a 404 —
     * a loop the engine manufactured and then refused.
     *
     * 🛑 **What terminates it is not the engine, it is §8.11.1's order.** The
     * existence probe runs *before* the unforced pass, so the browser's next
     * request for `/api/v1/projects.html` finds the file and never consults
     * the rules again. That is exactly how Read the Docs serves the same rule
     * ("redirects only apply on pages that don't exist"), and it is why the
     * single-pass reading is the correct one here rather than a chain.
     *
     * Server-side looping is impossible by construction either way: the fired
     * set grows strictly over a finite rule list, so the cap above is a
     * latency bound and not the loop guard it used to be.
     */
    public function test_a_rule_whose_target_falls_under_its_own_pattern_fires_once(): void
    {
        $engine = new RedirectEngine;

        foreach (['prefix', 'version_agnostic'] as $kind) {
            $set = new RedirectSet([
                [
                    'id' => 'r1',
                    'position' => 1,
                    'kind' => $kind,
                    'forced' => false,
                    'from' => '/api/:splat',
                    'to' => '/api/v1/:splat',
                    'status' => 301,
                ],
            ], regexEnabled: true);

            $match = $kind === 'prefix'
                ? $engine->follow($set, '/api/projects.html')
                : $engine->follow($set, '/en/latest/api/projects.html', 'en', 'latest');

            $this->assertSame(
                $kind === 'prefix' ? '/api/v1/projects.html' : '/en/latest/api/v1/projects.html',
                $match?->to,
                $kind.': one rewrite, not four and a 404',
            );

            /*
             * `->hops` and not `?->hops`: the assertion above narrows $match
             * to non-null, and phpstan-phpunit knows it. A redundant nullsafe
             * is a level-8 error here, which is the analyser being right —
             * `?->` where null is impossible reads as a case somebody handled.
             */
            $this->assertSame(1, $match->hops, $kind.': and it is reported as one hop');
        }
    }

    /** A chain inside the cap is followed and reported as one redirect. */
    public function test_a_chain_inside_the_cap_is_followed_server_side(): void
    {
        $this->redirects->create($this->project, RedirectKind::Exact, '/a.html', '/b.html');
        $this->redirects->create($this->project, RedirectKind::Exact, '/b.html', '/c.html');

        $set = $this->redirects->setFor((string) $this->project->id, 1);
        $match = (new RedirectEngine)->follow($set, '/a.html');

        $this->assertNotNull($match);
        $this->assertSame('/c.html', $match->to, 'the reader gets one redirect, not two round trips');
        $this->assertSame(2, $match->hops);
    }

    /**
     * 🛑 §17: "A 1,000-redirect project resolves in **one query** under 10
     * ms."
     *
     * Both halves asserted, and the query count is the one that constrains
     * the design: no index can answer "which of these patterns matches this
     * string", so the rules are loaded whole and matched in PHP. An
     * implementation that asked the database per rule would pass a timing
     * assertion on a fast machine and fail this one always.
     */
    #[Group('timing')]
    public function test_a_thousand_rules_resolve_in_one_query_under_ten_milliseconds(): void
    {
        $this->seedRules(1_000);

        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            $queries++;
        });

        $started = hrtime(true);
        $set = $this->redirects->setFor((string) $this->project->id, 7);
        $match = (new RedirectEngine)->follow($set, '/bulk/rule-999.html');
        $elapsed = (hrtime(true) - $started) / 1_000_000;

        $this->assertSame(1, $queries, '🛑 one query, whatever the rule count');
        $this->assertNotNull($match, 'the thousandth rule must still be reachable');
        $this->assertSame('/bulk/moved-999.html', $match->to);
        $this->assertLessThan(10.0, $elapsed, 'resolved in '.round($elapsed, 2).' ms');
    }

    /** And a second resolution costs no query at all, because of the epoch key. */
    public function test_a_repeat_resolution_is_served_from_the_epoch_keyed_cache(): void
    {
        $this->seedRules(50);
        $this->redirects->setFor((string) $this->project->id, 7);

        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            $queries++;
        });

        $this->redirects->setFor((string) $this->project->id, 7);

        $this->assertSame(0, $queries);
    }

    /**
     * 🛑 §8.11.2's open-redirect refusal, which is the one that keeps a
     * redirect rule from becoming an attack.
     */
    public function test_an_absolute_target_to_an_unproven_host_is_refused(): void
    {
        // §9.4's `redirect-006`: an open redirect to a host nobody proved.
        $this->assertSame('reject-at-save', AbuseCorpus::expect('redirect-006'));

        foreach (['https://evil.test/phish', 'http://evil.test/', '//evil.test/', '/\\evil.test'] as $target) {
            try {
                $this->redirects->create($this->project, RedirectKind::Exact, '/go.html', $target);
                $this->fail($target.' was accepted');
            } catch (RedirectRefused $refused) {
                $this->assertContains(
                    $refused->rejection,
                    [RedirectRejection::TargetNotProven, RedirectRejection::TargetMalformed],
                    'for '.$target,
                );
            }
        }
    }

    /**
     * 🛑 And credentials in the authority, which point somewhere other than
     * they read.
     */
    public function test_a_target_whose_authority_lies_is_refused(): void
    {
        $this->provenHost('docs.acme.example');

        try {
            $this->redirects->create(
                $this->project,
                RedirectKind::Exact,
                '/go.html',
                'https://docs.acme.example@evil.test/',
            );
            $this->fail('accepted');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::TargetMalformed, $refused->rejection);
        }
    }

    /**
     * An absolute target to a hostname this organisation **has** proven is
     * accepted — §8.11.2's second reading, and the reason it is the one
     * DocUp takes.
     */
    public function test_an_absolute_target_to_a_proven_host_is_accepted(): void
    {
        $this->provenHost('handbook.acme.example');

        $rule = $this->redirects->create(
            $this->project,
            RedirectKind::Exact,
            '/guide.html',
            'https://handbook.acme.example/guide/',
        );

        $this->assertSame('https://handbook.acme.example/guide/', $rule->to_target);
    }

    /** 🛑 Another organisation's proven host is still refused. */
    public function test_another_organisations_proven_host_is_refused(): void
    {
        $other = Organisation::query()->create([
            'name' => 'Other Co',
            'slug' => 'other-'.bin2hex(random_bytes(4)),
        ]);

        $this->provenHost('theirs.example', (string) $other->id);

        try {
            $this->redirects->create($this->project, RedirectKind::Exact, '/go.html', 'https://theirs.example/');
            $this->fail('accepted');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::TargetNotProven, $refused->rejection);
        }
    }

    /**
     * 🛑 The organisation's own domain, added and not yet proven, is refused
     * (RM-767, B62-5). The other cases were a host with no row and verified
     * hosts, so matching on `host` instead of the proven `claimed_host`
     * passed them all and let an organisation redirect to a host it had only
     * typed in.
     */
    public function test_its_own_unproven_domain_is_refused(): void
    {
        $domain = new Domain;
        $domain->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'host' => 'pending.acme.example',
            'kind' => 'custom',
            'state' => 'pending',
            'verified_at' => null,
        ])->save();

        try {
            $this->redirects->create($this->project, RedirectKind::Exact, '/go.html', 'https://pending.acme.example/');
            $this->fail('a pending, unproven domain was accepted as a redirect target');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::TargetNotProven, $refused->rejection);
        }
    }

    /** §8.11.2's four status codes, and nothing else. */
    public function test_only_the_four_documented_statuses_are_accepted(): void
    {
        foreach ([301, 302, 307, 308] as $status) {
            $rule = $this->redirects->create(
                $this->project,
                RedirectKind::Exact,
                '/s'.$status.'.html',
                '/t'.$status.'.html',
                $status,
            );

            $this->assertSame($status, $rule->status);
        }

        foreach ([200, 303, 310, 404, 500] as $status) {
            try {
                $this->redirects->create($this->project, RedirectKind::Exact, '/x.html', '/y.html', $status);
                $this->fail($status.' was accepted');
            } catch (RedirectRefused $refused) {
                $this->assertSame(RedirectRejection::StatusRefused, $refused->rejection);
            }
        }
    }

    /**
     * 🛑 A prefix rule whose target drops the splat sends a whole section to
     * one page.
     */
    public function test_a_prefix_rule_that_discards_its_remainder_is_refused(): void
    {
        try {
            $this->redirects->create($this->project, RedirectKind::Prefix, '/guide/:splat', '/handbook/');
            $this->fail('accepted');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::SplatMissing, $refused->rejection);
            $this->assertStringContainsString('every page under', $refused->getMessage());
        }
    }

    /**
     * 🛑 §8.11.2 as amended in Phase 34: a version-agnostic rule takes `:splat`.
     *
     * Read the Docs' own documented way to move a directory across every
     * version is its *Page* type with a trailing wildcard — `/api/*` →
     * `/api/v1/:splat` — and §8.21.1 requires that rule to import as one rule
     * rather than as a regular expression behind a kill switch or as a
     * hundred per-version rules that go stale.
     *
     * The assertion is on **two** versions and two languages from one rule,
     * because that is what "version-agnostic" is for, and on the remainder
     * surviving, because the pattern without the splat is a different rule
     * that must not also match.
     */
    /**
     * 🛑 RM-524, abuse corpus `redirect-009` (§8.11.2): a target filled in
     * from the request cannot leave the host. Each rule's template passed the
     * save-time checks, and each expanded to `//evil.example/…`, which a
     * browser reads as another host. Now such a rule does not fire.
     */
    public function test_a_target_filled_in_from_the_request_cannot_leave_the_host(): void
    {
        $this->assertSame('no-redirect', AbuseCorpus::expect('redirect-009'));
        config(['redirects.regex_enabled' => true]);

        $this->redirects->create($this->project, RedirectKind::Regex, '/blog(/.*)', '/$1');
        $this->redirects->create($this->project, RedirectKind::Prefix, '/go/:splat', '/:splat/evil.example/');
        $this->redirects->create($this->project, RedirectKind::Prefix, '/docs/:splat', '/manual/:splat');
        $set = $this->redirects->setFor((string) $this->project->id, 524);
        $engine = new RedirectEngine;

        $this->assertNull($engine->follow($set, '/blog/evil.example/login'), '🛑 a regex rule sent a reader off the host');
        $this->assertNull($engine->follow($set, '/go/'), '🛑 an empty splat sent a reader off the host');
        $this->assertSame('/manual/guide/', $engine->follow($set, '/docs/guide/')?->to, 'an ordinary prefix rule still fires');
    }

    /**
     * RM-528 (§8.11.2): a version-agnostic rule to a full address on a
     * verified domain sends every version there as written. Before, the
     * version root was put in front of it: `/en/v2https://…`.
     */
    public function test_a_version_agnostic_rule_to_a_full_address_is_sent_as_written(): void
    {
        $this->provenHost('handbook.acme.example');
        $this->redirects->create($this->project, RedirectKind::VersionAgnostic, '/api.html', 'https://handbook.acme.example/api.html');
        $set = $this->redirects->setFor((string) $this->project->id, 528);
        $engine = new RedirectEngine;

        $this->assertSame('https://handbook.acme.example/api.html', $engine->follow($set, '/en/v2/api.html', 'en', 'v2')?->to);
        $this->assertSame('https://handbook.acme.example/api.html', $engine->follow($set, '/ja/v9/api.html', 'ja', 'v9')?->to);
    }

    /**
     * RM-529 (§8.22.4): a rule changed through the API names the token's
     * person in the audit log, never "the system".
     */
    public function test_a_rule_change_names_who_made_it(): void
    {
        $actor = (string) User::factory()->create()->id;

        $rule = $this->redirects->create($this->project, RedirectKind::Exact, '/a.html', '/b.html', actorId: $actor);
        $this->redirects->setEnabled($rule, false, $actor);
        $this->redirects->delete($rule, $actor);

        $rows = DB::table('audit_events')->where('subject_id', $rule->id)->orderBy('sequence')->get(['action', 'actor_type', 'actor_id']);
        $this->assertSame(['redirect.rule_created', 'redirect.rule_disabled', 'redirect.rule_deleted'], $rows->pluck('action')->all());

        foreach ($rows as $row) {
            $this->assertSame('user', $row->actor_type);
            $this->assertSame($actor, $row->actor_id);
        }
    }

    /** RM-529 (§8.22.4): a rule whose audit row cannot be written is not made. */
    public function test_a_rule_whose_audit_write_fails_is_not_made(): void
    {
        config(['docup.audit.key' => null]);

        try {
            $this->redirects->create($this->project, RedirectKind::Exact, '/a.html', '/b.html');
            $this->fail('a rule was made with no audit key');
        } catch (\RuntimeException $refused) {
            // What matters is below: nothing stayed.
            $this->assertInstanceOf(AuditKeyMissing::class, $refused);
        }

        $this->assertFalse(DB::table('redirect_rules')->where('project_id', $this->project->id)->exists(), '🛑 a rule stood with no audit row');
    }

    public function test_a_version_agnostic_rule_carries_a_trailing_splat(): void
    {
        $this->redirects->create(
            $this->project,
            RedirectKind::VersionAgnostic,
            '/api/:splat',
            '/api/v1/:splat',
        );

        $set = $this->redirects->setFor((string) $this->project->id, 1);
        $engine = new RedirectEngine;

        $this->assertSame(
            '/en/latest/api/v1/projects.html',
            $engine->follow($set, '/en/latest/api/projects.html', 'en', 'latest')?->to,
        );

        $this->assertSame(
            '/ja/v2.0/api/v1/deep/page/',
            $engine->follow($set, '/ja/v2.0/api/deep/page/', 'ja', 'v2.0')?->to,
            'one rule, every version and every language',
        );

        $this->assertSame(
            '/en/latest/api/v1/',
            $engine->follow($set, '/en/latest/api/', 'en', 'latest')?->to,
            'the section root matches with an empty remainder, as a prefix rule does',
        );

        $this->assertNull(
            $engine->follow($set, '/en/latest/guide/intro.html', 'en', 'latest'),
            'a path outside the scope is left alone',
        );
    }

    /**
     * RM-407: §8.6.9's other two schemes put fewer segments in a path, or none,
     * and a rule for every version has to fire under each. It never did: the
     * engine looked for a language and a version whatever the project's scheme.
     */
    public function test_a_version_agnostic_rule_fires_under_every_address_scheme(): void
    {
        $this->redirects->create($this->project, RedirectKind::VersionAgnostic, '/old.html', '/new.html');
        $this->redirects->create($this->project, RedirectKind::VersionAgnostic, '/api/:splat', '/api/v1/:splat');

        $set = $this->redirects->setFor((string) $this->project->id, 1);
        $to = static fn (string $path, string $scheme, string $language = 'en', string $version = 'v2'): ?string => (new RedirectEngine)
            ->follow($set, $path, $language, $version, scheme: $scheme)?->to;

        $this->assertSame('/en/v2/new.html', $to('/en/v2/old.html', 'lang_and_version'));
        $this->assertSame('/v2/new.html', $to('/v2/old.html', 'multi_version'));
        $this->assertSame('/v2/api/v1/page.html', $to('/v2/api/page.html', 'multi_version', language: ''));
        $this->assertSame('/new.html', $to('/old.html', 'single_version'));
        $this->assertSame('/api/v1/page.html', $to('/api/page.html', 'single_version', language: '', version: ''));

        // A path of another shape is not the rule's, and neither is one whose
        // segments are not known.
        $this->assertNull($to('/en/v2/old.html', 'multi_version'));
        $this->assertNull($to('/old.html', 'lang_and_version'));
        $this->assertNull($to('/en/v2/old.html', 'lang_and_version', language: ''));
        $this->assertNull($to('/v2/old.html', 'multi_version', version: ''));
    }

    /**
     * 🛑 And the non-splat form still means **exactly** that page.
     *
     * A version-agnostic rule without a splat is Read the Docs' plain page
     * redirect, and it must not start behaving like a prefix now that the
     * kind can carry one.
     */
    public function test_a_version_agnostic_rule_without_a_splat_is_still_one_page(): void
    {
        $this->redirects->create(
            $this->project,
            RedirectKind::VersionAgnostic,
            '/example.html',
            '/examples/intro.html',
        );

        $set = $this->redirects->setFor((string) $this->project->id, 1);
        $engine = new RedirectEngine;

        $this->assertSame(
            '/en/stable/examples/intro.html',
            $engine->follow($set, '/en/stable/example.html', 'en', 'stable')?->to,
        );

        $this->assertNull(
            $engine->follow($set, '/en/stable/example.html.orig', 'en', 'stable'),
            'the page, not a prefix of it',
        );
    }

    /**
     * 🛑 A version-agnostic target that drops the remainder is refused too.
     *
     * The same refusal `prefix` has, and the reason the question lives on
     * `RedirectKind::carriesSplat()`: `Redirects` asks it twice, and adding a
     * kind at one call site and not the other would store a rule sending
     * every page under a section to one page.
     */
    public function test_a_version_agnostic_rule_that_discards_its_remainder_is_refused(): void
    {
        try {
            $this->redirects->create($this->project, RedirectKind::VersionAgnostic, '/api/:splat', '/api/v1/');
            $this->fail('accepted');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::SplatMissing, $refused->rejection);
        }
    }

    /**
     * 🛑 An infix splat is refused rather than stored.
     *
     * Both matchers strip the splat off the **end** and treat the rest as a
     * literal prefix, so `/a/:splat/b` stores cleanly and then matches
     * nothing at all — a rule an operator can see and cannot get to fire,
     * with no error anywhere to explain it. Read the Docs refuses the same
     * shape: "Prefix and infix wildcards are not supported."
     */
    public function test_an_infix_splat_is_refused_for_both_kinds_that_carry_one(): void
    {
        foreach ([RedirectKind::Prefix, RedirectKind::VersionAgnostic] as $kind) {
            try {
                $this->redirects->create($this->project, $kind, '/a/:splat/b', '/c/:splat');
                $this->fail($kind->value.' accepted an infix splat');
            } catch (RedirectRefused $refused) {
                $this->assertSame(RedirectRejection::PatternMalformed, $refused->rejection);
                $this->assertStringContainsString('must be the end of the pattern', $refused->getMessage());
            }
        }
    }

    /** Creating a rule moves the routing epoch, so the cache key changes. */
    public function test_creating_a_rule_moves_the_routing_epoch(): void
    {
        $before = (int) DB::table('projects')->where('id', $this->project->id)->value('routing_epoch');

        $this->redirects->create($this->project, RedirectKind::Exact, '/a.html', '/b.html');

        $after = (int) DB::table('projects')->where('id', $this->project->id)->value('routing_epoch');

        $this->assertGreaterThan($before, $after, '§8.9.10: a rule change is picked up by a different cache key');
    }

    /** A disabled rule is skipped and keeps its position. */
    public function test_a_disabled_rule_is_skipped_and_keeps_its_position(): void
    {
        $rule = $this->redirects->create($this->project, RedirectKind::Exact, '/a.html', '/b.html');

        $this->redirects->setEnabled($rule, false);

        $set = $this->redirects->setFor((string) $this->project->id, 99);

        $this->assertTrue($set->isEmpty());
        $this->assertSame(
            1,
            (int) DB::table('redirect_rules')->where('id', $rule->id)->value('position'),
            'the position is kept, so turning it back on is not a retype',
        );
    }

    private function seedRules(int $count): void
    {
        $rows = [];
        $now = Carbon::now()->format('Y-m-d H:i:s.v');

        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'id' => Uuid::v7(),
                'organisation_id' => $this->organisation->id,
                'project_id' => $this->project->id,
                'position' => $i + 1,
                'kind' => 'exact',
                'forced' => false,
                'from_pattern' => '/bulk/rule-'.$i.'.html',
                'to_target' => '/bulk/moved-'.$i.'.html',
                'status' => 301,
                'enabled' => true,
                'description' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 250) as $chunk) {
            DB::table('redirect_rules')->insert($chunk);
        }
    }

    // ------------------------------------- §8.11.2's derived-target kinds

    /**
     * 🛑 **A shipped defect: neither URL-style kind could be created.**
     *
     * §8.11.2's `clean_url` and `html_extension` take a **scope**, not a
     * destination — {@see Redirects::normaliseTarget()} says so in its own
     * comment, and returns early rather than validating `/` as a target. The
     * cycle detector three statements earlier did not share that knowledge,
     * read the scope as a literal edge, and refused `/ → /` as a self-loop.
     * So two of the six redirect types were impossible to create at any
     * scope, including through the API, and the root scope is
     * the commonest one there is.
     *
     * Found by §8.21.1's importer, because `html_to_clean_url` is what a Read
     * the Docs project has after a theme switch to directory URLs. Fixed by
     * reading {@see RedirectKind::derivesTarget()} at the cycle check as well
     * as at target normalisation — one declaration, two enforcers.
     */
    public function test_a_clean_url_rule_is_creatable_at_the_root_scope(): void
    {
        $rule = $this->redirects->create($this->project, RedirectKind::CleanUrl, '/', '/');

        $this->assertSame(RedirectKind::CleanUrl, $rule->kind);
        $this->assertSame('/', $rule->from_pattern);
        $this->assertSame('/', $rule->to_target);
    }

    public function test_an_html_extension_rule_is_creatable_at_the_root_scope(): void
    {
        $rule = $this->redirects->create($this->project, RedirectKind::HtmlExtension, '/', '/');

        $this->assertSame(RedirectKind::HtmlExtension, $rule->kind);
        $this->assertSame('/', $rule->to_target);
    }

    public function test_two_derived_target_rules_of_the_same_kind_coexist(): void
    {
        $this->redirects->create($this->project, RedirectKind::CleanUrl, '/guides/', '/guides/');
        $second = $this->redirects->create($this->project, RedirectKind::CleanUrl, '/reference/', '/reference/');

        $this->assertSame('/reference/', $second->to_target);
    }

    /**
     * 🛑 One scope cannot be both. The pair is a contradiction rather than
     * a loop — §8.11.3's fire-once rule means the request terminates — but
     * half the project's URLs would land wherever the lower position said,
     * while the operator reads their configuration as if both applied. The
     * cycle detector structurally cannot see it, because neither rule has a
     * literal edge to put in the graph.
     */
    public function test_the_opposite_derivation_on_an_overlapping_scope_is_refused(): void
    {
        $this->redirects->create($this->project, RedirectKind::CleanUrl, '/', '/');

        try {
            $this->redirects->create($this->project, RedirectKind::HtmlExtension, '/', '/');
            $this->fail('one scope cannot be both clean_url and html_extension');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::CycleDetected->value, $refused->identifier());
        }
    }

    public function test_the_opposite_derivation_on_a_disjoint_scope_is_allowed(): void
    {
        $this->redirects->create($this->project, RedirectKind::CleanUrl, '/guides/', '/guides/');

        $other = $this->redirects->create($this->project, RedirectKind::HtmlExtension, '/api/', '/api/');

        $this->assertSame('/api/', $other->to_target);
    }

    /**
     * 🛑 The relaxation above must not relax the thing §17 names: "an
     * A→B→A cycle is rejected at save time". A derived-target rule in the
     * set must not hide a literal cycle formed by rules that have one.
     */
    public function test_a_literal_cycle_is_still_refused_beside_a_derived_target_rule(): void
    {
        $this->redirects->create($this->project, RedirectKind::CleanUrl, '/', '/');
        $this->redirects->create($this->project, RedirectKind::Exact, '/a.html', '/b.html');

        try {
            $this->redirects->create($this->project, RedirectKind::Exact, '/b.html', '/a.html');
            $this->fail('A→B→A must still be refused at save time');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::CycleDetected->value, $refused->identifier());
        }
    }

    /**
     * 🛑 A rule placed ahead of an older one for the same path is judged
     * where the engine meets it. Appended last, `/a → /b` at position 1 was
     * hidden by `/a → /c` at 5, so with `/b → /a` at 6 it was saved and the
     * engine looped (RM-797, B08-10).
     */
    public function test_a_rule_placed_ahead_of_an_older_one_is_checked_in_its_place(): void
    {
        $this->redirects->create($this->project, RedirectKind::Exact, '/a.html', '/c.html', position: 5);
        $this->redirects->create($this->project, RedirectKind::Exact, '/b.html', '/a.html', position: 6);

        try {
            $this->redirects->create($this->project, RedirectKind::Exact, '/a.html', '/b.html', position: 1);
            $this->fail('a rule that loops ahead of the older one was saved');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::CycleDetected, $refused->rejection);
        }
    }

    /** 🛑 A full-address target keeps its `#section`, as a path does (RM-797, B08-11). */
    public function test_an_absolute_target_keeps_its_fragment(): void
    {
        $this->provenHost('handbook.acme.example');

        $rule = $this->redirects->create($this->project, RedirectKind::Exact, '/install.html', 'https://handbook.acme.example/guide/#install');

        $this->assertSame('https://handbook.acme.example/guide/#install', $rule->to_target);
    }

    /**
     * 🛑 A `prefix` pattern without `:splat` is refused. It sent every page
     * under it to one page, and was refused only when the splat was in the
     * pattern (RM-797, B08-9).
     */
    public function test_a_prefix_pattern_without_its_splat_is_refused(): void
    {
        try {
            $this->redirects->create($this->project, RedirectKind::Prefix, '/en/v2/guide/', '/en/v2/handbook/');
            $this->fail('a prefix rule without :splat was saved');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::SplatMissing, $refused->rejection);
        }

        $rule = $this->redirects->create($this->project, RedirectKind::Prefix, '/en/v2/guide/:splat', '/en/v2/handbook/:splat');
        $this->assertSame('/en/v2/guide/:splat', $rule->from_pattern);
    }

    /**
     * 🛑 The clean-URL conflict is judged by the patterns, which the engine
     * scopes by, and the pattern is stored as the scope. It compared `to`,
     * which the engine never read, so two different scopes sent with `to: /`
     * were refused and one scope sent with two targets was accepted (RM-797,
     * B08-8).
     */
    public function test_the_clean_url_conflict_is_judged_by_the_patterns(): void
    {
        $this->redirects->create($this->project, RedirectKind::CleanUrl, '/en/v1/', '/');
        $other = $this->redirects->create($this->project, RedirectKind::HtmlExtension, '/en/v2/', '/');
        $this->assertSame('/en/v2/', $other->to_target, 'the pattern is the scope');

        try {
            $this->redirects->create($this->project, RedirectKind::HtmlExtension, '/en/v1/', '/x');
            $this->fail('one scope was made both clean_url and html_extension');
        } catch (RedirectRefused $refused) {
            $this->assertSame(RedirectRejection::CycleDetected, $refused->rejection);
        }
    }

    /** A hostname with a proven claim, which is what §8.11.2 gates on. */
    private function provenHost(string $host, ?string $organisationId = null): Domain
    {
        $domain = new Domain;

        $domain->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisationId ?? $this->organisation->id,
            'host' => $host,
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => Carbon::now(),
        ])->save();

        return $domain;
    }
}
