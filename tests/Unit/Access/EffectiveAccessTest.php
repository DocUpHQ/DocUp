<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Access\AccessDecision;
use App\Access\AccessLeaf;
use App\Access\AccessReason;
use App\Access\AccessRequest;
use App\Access\AccessSurface;
use App\Access\ComponentCeiling;
use App\Access\CredentialScope;
use App\Access\EffectiveAccess;
use App\Access\PolicyRule;
use App\Access\ReaderContext;
use App\Access\ReaderPolicy;
use App\Access\Requirement;
use App\Auth\AccessLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\AbuseCorpus;

/**
 * 🛑 §12.3's six conjuncts, one at a time, plus §8.12.23's status rules.
 *
 * ```
 * decision = DENY unless ALL of:
 *   project.visibility permits                                (§8.2.10)
 *   reader_policy first-match rule effect = allow             (§8.12.6)
 *   project_version.visibility permits                        (§8.6.2)
 *   domain_mount.mount_exposure permits   — narrow only       (§8.10.1)
 *   component.min_access_snapshot permits — AFTER mount match (§8.7.7)
 *   share/bearer scope covers (project, version, path)
 * ```
 *
 * The generated table in {@see DecisionTableTest} drives every combination of
 * the conjunction's inputs. These are the cases it holds constant (the checks
 * made before the conjunction, the status rules, and rule matching by time and
 * path), and each requirement's own sentence as a test that can be found by
 * its name.
 */
final class EffectiveAccessTest extends TestCase
{
    /** 🛑 §8.2.10's kill switch dominates a permissive version and a permissive rule. */
    public function test_project_visibility_dominates_everything(): void
    {
        $decision = EffectiveAccess::decide($this->request(
            projectVisibility: AccessLevel::Members,
            versionVisibility: AccessLevel::Public,
            // A rule that admits everybody, on a project that admits nobody.
            policy: ReaderPolicy::of([$this->publicRule()]),
            reader: ReaderContext::anonymous(),
        ));

        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessReason::ProjectVisibility, $decision->reason);
        $this->assertSame(
            AccessLevel::Members,
            $decision->required,
            'the strongest demand is reported even when an earlier conjunct refused',
        );
    }

    /**
     * 🛑 §8.2.10 and §12.3 (RM-427), abuse corpus `authz-036`: a rule met by
     * somebody who proved nothing confers no level, however precisely it names
     * the page.
     *
     * `{public}` on one version made that version outrank the project's own
     * setting, so the kill switch did not stop an anonymous visitor. All four
     * columns are asked, because all four were passed.
     */
    public function test_a_rule_anybody_meets_opens_nothing_the_levels_refuse(): void
    {
        $network = new ReaderContext(satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Gate]);

        $rules = [
            'public, by version' => [$this->publicRule(versionSlugs: ['v2']), ReaderContext::anonymous(), false],
            'public, by path' => [$this->rule(['leaf' => 'public'], pathPrefixes: ['/guide']), ReaderContext::anonymous(), false],
            'network, by version' => [$this->rule(['leaf' => 'gate'], versionSlugs: ['v2'], networkOnly: true), $network, true],
        ];

        /** @var array<string, array{projectVisibility?: AccessLevel, versionVisibility?: AccessLevel, mountExposure?: string, componentMinAccess?: AccessLevel}> $columns */
        $columns = [
            AbuseCorpus::expect('authz-036') => ['projectVisibility' => AccessLevel::Members],
            'version_visibility' => ['versionVisibility' => AccessLevel::Restricted],
            'mount_exposure' => ['mountExposure' => 'members'],
            'component_min_access' => ['componentMinAccess' => AccessLevel::Members],
        ];

        foreach ($rules as $what => [$rule, $reader, $networkOnly]) {
            $policy = ReaderPolicy::of([$rule], allowNetworkOnlyAccess: $networkOnly);

            $this->assertTrue(EffectiveAccess::decide($this->request(policy: $policy, reader: $reader))->allowed, $what.' opens a public page');

            foreach ($columns as $reason => $column) {
                $decision = EffectiveAccess::decide($this->request(...$column, policy: $policy, reader: $reader));

                $this->assertFalse($decision->allowed, "🛑 {$what}, against {$reason}");
                $this->assertSame($reason, $decision->reason->value, $what);
            }
        }
    }

    /**
     * 🛑 §12.3, §8.12.6 (RM-431), abuse corpus `authz-037`: only a branch the
     * reader met is credited, and a link or a token counts only where it
     * reaches.
     *
     * "Signed in at the office, or a link": the reader is signed in, at home,
     * with a link to one directory. Neither credential opens the rest.
     */
    public function test_a_branch_the_reader_did_not_meet_is_not_credited(): void
    {
        $rule = $this->rule(['any' => [
            ['all' => [['leaf' => 'binding'], ['leaf' => 'gate']]],
            ['leaf' => 'share'],
        ]]);

        $holding = static fn (AccessLeaf ...$leaves): ReaderContext => new ReaderContext(
            level: AccessLevel::Authenticated,
            satisfiedLeaves: [AccessLeaf::Public, ...array_values($leaves)],
            credentialPresented: true,
            subject: 'subject',
            scopes: ['share' => new CredentialScope(pathPrefixes: ['/guide'])],
        );

        $ask = fn (ReaderContext $reader, string $path): AccessDecision => EffectiveAccess::decide(
            $this->request(policy: ReaderPolicy::of([$rule]), reader: $reader, path: $path),
        );

        $this->assertSame(AccessReason::RequirementUnsatisfied, $ask($holding(AccessLeaf::Binding), '/secret.html')->reason, 'signed in, off the network');
        $this->assertSame(AccessReason::ScopeMismatch, $ask($holding(AccessLeaf::Share), '/secret.html')->reason, 'the link alone');

        $both = $holding(AccessLeaf::Binding, AccessLeaf::Share);
        $refused = $ask($both, '/secret.html');
        $this->assertFalse($refused->allowed, '🛑 the two together opened what neither does');
        $this->assertSame(AbuseCorpus::expect('authz-037'), $refused->reason->value);

        $guide = $ask($both, '/guide/intro.html');
        $this->assertTrue($guide->allowed);
        $this->assertSame(AccessLeaf::Share, $guide->satisfiedBy, 'the link is what admitted them');

        $office = $ask($holding(AccessLeaf::Binding, AccessLeaf::Gate, AccessLeaf::Share), '/secret.html');
        $this->assertTrue($office->allowed, 'at the office the first branch is met, and the link narrows nothing');
        $this->assertSame(AccessLeaf::Binding, $office->satisfiedBy);
    }

    /** §12.3: a link that stops short does not hide a token that reaches (RM-431). */
    public function test_a_credential_that_reaches_is_credited_ahead_of_one_that_does_not(): void
    {
        $reader = new ReaderContext(
            level: AccessLevel::Authenticated,
            satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Share, AccessLeaf::Bearer],
            credentialPresented: true,
            subject: 'subject',
            scopes: [
                'share' => new CredentialScope(pathPrefixes: ['/guide']),
                'bearer' => new CredentialScope,
            ],
        );
        $policy = ReaderPolicy::of([$this->rule(['any' => [['leaf' => 'share'], ['leaf' => 'bearer']]])]);

        $api = EffectiveAccess::decide($this->request(policy: $policy, reader: $reader, path: '/api/index.html'));
        $this->assertTrue($api->allowed);
        $this->assertSame(AccessLeaf::Bearer, $api->satisfiedBy);

        /* And `all` needs both to reach, whichever is the stronger. */
        $both = ReaderPolicy::of([$this->rule(['all' => [['leaf' => 'share'], ['leaf' => 'bearer']]])]);
        $this->assertSame(
            AccessReason::ScopeMismatch,
            EffectiveAccess::decide($this->request(policy: $both, reader: $reader, path: '/api/index.html'))->reason,
        );
    }

    /**
     * 🛑 §8.12.19: "A zero-rule policy MUST deny with a red banner."
     *
     * And it must be distinguishable from "no rule matched", because the two
     * need different operator responses: no match means the selectors are
     * wrong, no rules means nobody has written one.
     */
    public function test_a_zero_rule_policy_denies(): void
    {
        $empty = EffectiveAccess::decide($this->request(policy: ReaderPolicy::of([])));

        $this->assertFalse($empty->allowed);
        $this->assertSame(AccessReason::PolicyEmpty, $empty->reason);

        // A policy with a rule that does not match this version.
        $noMatch = EffectiveAccess::decide($this->request(
            policy: ReaderPolicy::of([$this->publicRule(versionSlugs: ['v1'])]),
        ));

        $this->assertFalse($noMatch->allowed);
        $this->assertSame(AccessReason::PolicyDefaultDeny, $noMatch->reason);
    }

    /**
     * 🛑 §8.12.6's first-match-wins, and the half that is easy to get wrong:
     * evaluation **stops** at the first matching rule.
     *
     * A deny at position 1 is not overridden by an allow at position 2. The
     * natural way to read an ordered rule list is to iterate it looking for an
     * allow, and that turns a list containing a deny into a list that ignores
     * it — which is why §17 gives the policy tables a sole-reader architecture
     * test.
     */
    public function test_a_deny_at_the_first_match_is_not_overridden_by_a_later_allow(): void
    {
        $decision = EffectiveAccess::decide($this->request(
            policy: ReaderPolicy::of([
                new PolicyRule(
                    id: null,
                    position: 1,
                    label: 'the internal section is nobody\'s',
                    allow: false,
                    requirement: Requirement::parse(['leaf' => 'public']),
                    pathPrefixes: ['/internal'],
                ),
                $this->publicRule(position: 2),
            ]),
            path: '/internal/runbook.html',
        ));

        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessReason::RuleDenied, $decision->reason);
        $this->assertSame(1, $decision->rule?->position);
    }

    /**
     * 🛑 §12.3's `restricted` rung: an explicit allow rule **naming** the
     * version, and nothing weaker.
     *
     * > "`restricted` … only a reader satisfying an explicit allow rule naming
     * > this component or version."
     *
     * This is what makes the fourth level different from `members`. Without it
     * the two would behave identically and the lattice would have three values
     * and a label.
     */
    public function test_restricted_needs_a_rule_that_names_the_resource(): void
    {
        $wildcard = EffectiveAccess::decide($this->request(
            versionVisibility: AccessLevel::Restricted,
            policy: ReaderPolicy::of([$this->bindingRule()]),
            reader: ReaderContext::member('subject'),
        ));

        $this->assertFalse($wildcard->allowed, 'a wildcard rule cannot reach a restricted version');
        $this->assertSame(AccessReason::VersionVisibility, $wildcard->reason);

        $named = EffectiveAccess::decide($this->request(
            versionVisibility: AccessLevel::Restricted,
            policy: ReaderPolicy::of([$this->bindingRule(versionSlugs: ['v2'])]),
            reader: ReaderContext::member('subject'),
        ));

        $this->assertTrue($named->allowed, 'a rule naming the version reaches it');
        $this->assertSame(AccessLevel::Restricted, $named->established);
    }

    /**
     * 🛑 RM-480: a path of `/`, or an empty one, means "the whole version",
     * so it names nothing and cannot reach `restricted`. A real prefix still
     * names the component.
     */
    public function test_a_root_path_does_not_name_the_resource(): void
    {
        foreach ([['/'], [''], ['/', '/guide']] as $prefixes) {
            $decision = EffectiveAccess::decide($this->request(
                versionVisibility: AccessLevel::Restricted,
                policy: ReaderPolicy::of([$this->rule(['leaf' => 'binding', 'driver' => 'oidc'], pathPrefixes: $prefixes)]),
                reader: ReaderContext::member('subject'),
            ));

            $this->assertFalse($decision->allowed, 'paths '.json_encode($prefixes).' must not reach a restricted version');
            $this->assertSame(AccessReason::VersionVisibility, $decision->reason);
        }

        $named = EffectiveAccess::decide($this->request(
            versionVisibility: AccessLevel::Restricted,
            policy: ReaderPolicy::of([$this->rule(['leaf' => 'binding', 'driver' => 'oidc'], pathPrefixes: ['/guide'])]),
            reader: ReaderContext::member('subject'),
        ));

        $this->assertTrue($named->allowed, 'a rule naming /guide still reaches a restricted version there');
        $this->assertSame(AccessLevel::Restricted, $named->established);
    }

    /**
     * 🛑 RM-482: a rule needing a sign-in **and** a share link checks the
     * link's scope, because in an `all` group the link is a satisfying leaf.
     * And under `any`, each scoped leaf counts only where its own scope
     * reaches, so a link for `/guide` does not hide a token for `/api`.
     */
    public function test_a_scoped_leaf_inside_a_group_is_judged_on_its_own_scope(): void
    {
        $project = str_repeat("\x22", 16);
        $contractor = new ReaderContext(
            level: AccessLevel::Members,
            satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Binding, AccessLeaf::Share],
            credentialPresented: true,
            subject: 'contractor',
            scopes: [AccessLeaf::Share->value => new CredentialScope(projectId: $project, pathPrefixes: ['/guide'])],
        );
        $both = ReaderPolicy::of([$this->rule(['all' => [
            ['leaf' => 'binding', 'driver' => 'oidc'],
            ['leaf' => 'share', 'driver' => 'shared_link'],
        ]])]);

        $inside = EffectiveAccess::decide($this->request(policy: $both, reader: $contractor, path: '/guide/intro.html'));
        $this->assertTrue($inside->allowed, 'the link covers /guide');

        $outside = EffectiveAccess::decide($this->request(policy: $both, reader: $contractor, path: '/finance/q3.html'));
        $this->assertFalse($outside->allowed, 'the link does not cover /finance, and the sign-in alone does not meet the rule');
        $this->assertSame(AccessReason::ScopeMismatch, $outside->reason);

        $twoCredentials = new ReaderContext(
            level: AccessLevel::Authenticated,
            satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Share, AccessLeaf::Bearer],
            credentialPresented: true,
            subject: 'holder',
            scopes: [
                AccessLeaf::Share->value => new CredentialScope(projectId: $project, pathPrefixes: ['/guide']),
                AccessLeaf::Bearer->value => new CredentialScope(projectId: $project, pathPrefixes: ['/api']),
            ],
        );
        $either = ReaderPolicy::of([$this->rule(['any' => [
            ['leaf' => 'share', 'driver' => 'shared_link'],
            ['leaf' => 'bearer', 'driver' => 'reader_token'],
        ]])]);

        $api = EffectiveAccess::decide($this->request(policy: $either, reader: $twoCredentials, path: '/api/v1.html'));
        $this->assertTrue($api->allowed, 'the token covers /api even though the link outranks it');
        $this->assertSame(AccessLeaf::Bearer, $api->satisfiedBy);
    }

    /**
     * 🛑 On a public project, a refusal no sign-in can lift keeps its reason
     * and the deny status: a deny rule, an empty policy, no rule matched. They
     * were all a 401 challenge recorded as `authentication_required`
     * (RM-789, B01-11).
     */
    public function test_a_refusal_no_sign_in_lifts_is_not_a_challenge(): void
    {
        $cases = [
            'a deny rule' => [ReaderPolicy::of([new PolicyRule(
                id: null,
                position: 1,
                label: 'deny everybody',
                allow: false,
                requirement: Requirement::parse(['leaf' => 'public'], false),
                versionSlugs: [],
                pathPrefixes: [],
            )]), AccessReason::RuleDenied],
            'an empty policy' => [ReaderPolicy::of([]), AccessReason::PolicyEmpty],
        ];

        foreach ($cases as $what => [$policy, $reason]) {
            $decision = EffectiveAccess::decide($this->request(policy: $policy, existencePublic: true));

            $this->assertFalse($decision->allowed, $what);
            $this->assertSame($reason, $decision->reason, $what);
            $this->assertSame(404, $decision->status, $what);
        }

        // And a refusal a sign-in can lift is still challenged.
        $members = EffectiveAccess::decide($this->request(versionVisibility: AccessLevel::Members, existencePublic: true));
        $this->assertSame(401, $members->status);
        $this->assertSame(AccessReason::AuthenticationRequired, $members->reason);
    }

    /**
     * 🛑 A scoped credential is refused for another project, and for another
     * version only. Every scope in the decision table matched the request's
     * project and differed only by path, so deleting the project comparison
     * from CredentialScope::covers() passed the suite (RM-789, B67-3).
     */
    public function test_a_scope_for_another_project_or_version_is_refused(): void
    {
        $project = str_repeat("\x22", 16);
        $policy = ReaderPolicy::of([$this->rule(['any' => [['leaf' => 'share', 'driver' => 'shared_link']]])]);
        $holder = static fn (CredentialScope $scope): ReaderContext => new ReaderContext(
            level: AccessLevel::Authenticated,
            satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Share],
            credentialPresented: true,
            subject: 'holder',
            scopes: [AccessLeaf::Share->value => $scope],
        );
        $decide = fn (CredentialScope $scope) => EffectiveAccess::decide($this->request(
            projectVisibility: AccessLevel::Authenticated,
            versionVisibility: AccessLevel::Authenticated,
            policy: $policy,
            reader: $holder($scope),
        ));

        $this->assertTrue($decide(new CredentialScope(projectId: $project, versionSlugs: ['v2']))->allowed, 'the control: a scope that covers it');

        $elsewhere = $decide(new CredentialScope(projectId: str_repeat("\x33", 16), versionSlugs: ['v2']));
        $this->assertFalse($elsewhere->allowed, 'a link for another project opened this one');
        $this->assertSame(AccessReason::ScopeMismatch, $elsewhere->reason);

        $otherVersion = $decide(new CredentialScope(projectId: $project, versionSlugs: ['v9']));
        $this->assertFalse($otherVersion->allowed, 'a link for another version opened this one');
        $this->assertSame(AccessReason::ScopeMismatch, $otherVersion->reason);
    }

    /**
     * 🛑 §8.10.1's `mount_exposure` narrows one domain and widens none.
     *
     * §17's exit criterion: "A per-domain override that would widen access is
     * rejected; one that narrows is accepted." The write-time half is
     * `ReaderPolicies::assertOverrideNarrows()`; this is the read-time half,
     * which has to hold even for a row that predates the refusal.
     */
    public function test_mount_exposure_narrows_and_never_widens(): void
    {
        // Narrowing: a public project exposed at `members` on this domain.
        $narrowed = EffectiveAccess::decide($this->request(
            projectVisibility: AccessLevel::Public,
            versionVisibility: AccessLevel::Public,
            mountExposure: 'members',
            reader: ReaderContext::anonymous(),
        ));

        $this->assertFalse($narrowed->allowed);
        $this->assertSame(AccessReason::MountExposure, $narrowed->reason);

        /*
         * 🛑 And the widening direction has no effect, which is the property
         * that matters: a stored `public` exposure on a `members` project — a
         * row written before the refusal existed, or by hand — must not open
         * it. §12.3's intersection is the maximum of the demands, so the
         * project's own value stands.
         */
        $widened = EffectiveAccess::decide($this->request(
            projectVisibility: AccessLevel::Members,
            versionVisibility: AccessLevel::Public,
            mountExposure: 'public',
            reader: ReaderContext::anonymous(),
        ));

        $this->assertFalse($widened->allowed, '🛑 a widening exposure must not open a guarded project');
        $this->assertSame(AccessReason::ProjectVisibility, $widened->reason);
    }

    /** `inherit` takes the project's value, which is what the sentinel means. */
    public function test_inherit_resolves_to_the_project_visibility(): void
    {
        $request = $this->request(
            projectVisibility: AccessLevel::Members,
            mountExposure: 'inherit',
        );

        $this->assertSame(AccessLevel::Members, $request->resolvedMountExposure());

        // And so does a value this code has not been taught, which is the
        // fail-safe direction.
        $this->assertSame(
            AccessLevel::Members,
            $this->request(projectVisibility: AccessLevel::Members, mountExposure: 'something_new')
                ->resolvedMountExposure(),
        );
    }

    /**
     * 🛑 §8.7.7's component ceiling, which is checked **after** mount matching
     * and can refuse a request every other conjunct allowed.
     *
     * The requirement's reason: without it "any project admin in the
     * organisation can mount any component onto a public project — a
     * declassification primitive in a product whose headline feature is
     * per-project authentication".
     */
    public function test_the_component_ceiling_can_refuse_what_the_version_allowed(): void
    {
        $decision = EffectiveAccess::decide($this->request(
            projectVisibility: AccessLevel::Public,
            versionVisibility: AccessLevel::Public,
            componentMinAccess: AccessLevel::Members,
            reader: ReaderContext::anonymous(),
        ));

        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessReason::ComponentMinAccess, $decision->reason);
        $this->assertSame(AccessLevel::Members, $decision->required);

        // A member passes it, and the public project stays public for them.
        $member = EffectiveAccess::decide($this->request(
            componentMinAccess: AccessLevel::Members,
            reader: ReaderContext::member('subject'),
        ));

        $this->assertTrue($member->allowed);
    }

    /**
     * 🛑 §12.3's last conjunct: a share or bearer scope that does not cover the
     * path refuses — **and only when that leaf was the satisfying one**.
     */
    public function test_a_bearer_scope_must_cover_the_path(): void
    {
        $scoped = new ReaderContext(
            level: AccessLevel::Authenticated,
            satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Bearer],
            credentialPresented: true,
            scope: new CredentialScope(pathPrefixes: ['/api']),
            subject: 'token-subject',
        );

        $policy = ReaderPolicy::of([
            new PolicyRule(
                id: null,
                position: 1,
                label: 'token readers',
                allow: true,
                requirement: Requirement::parse(['leaf' => 'bearer', 'driver' => 'reader_token']),
            ),
        ]);

        $covered = EffectiveAccess::decide($this->request(policy: $policy, reader: $scoped, path: '/api/v1.html'));

        $this->assertTrue($covered->allowed);
        $this->assertSame(AccessLeaf::Bearer, $covered->satisfiedBy);

        $outside = EffectiveAccess::decide($this->request(policy: $policy, reader: $scoped, path: '/guide/intro.html'));

        $this->assertFalse($outside->allowed);
        $this->assertSame(AccessReason::ScopeMismatch, $outside->reason);
    }

    /**
     * 🛑 S1-01 (§9.4's `authz-007`): the scope conjunct with **no** reader policy.
     *
     * Without a policy, no rule names a satisfying leaf, and the conjunct was
     * once skipped. A share link is identity-bearing, so it raises its holder
     * to `authenticated`, and the lattice then admitted them to every
     * `authenticated` version, path and mount of the project. The link was
     * issued for one page, for a contractor.
     */
    public function test_a_share_scope_must_cover_the_request_without_a_reader_policy(): void
    {
        $this->assertSame(AccessReason::ScopeMismatch->value, AbuseCorpus::expect('authz-007'));

        $link = $this->scopedReader(AccessLeaf::Share, new CredentialScope(
            projectId: str_repeat("\x22", 16),
            versionSlugs: ['v2'],
            pathPrefixes: ['/guide/onboarding/'],
        ));

        $inside = EffectiveAccess::decide($this->request(
            projectVisibility: AccessLevel::Authenticated,
            reader: $link,
            path: '/guide/onboarding/day-one.html',
        ));

        $this->assertTrue($inside->allowed);
        $this->assertSame(AccessLeaf::Share, $inside->satisfiedBy);

        foreach (['/guide/intro.html', '/admin/runbook.html'] as $outsidePath) {
            $outside = EffectiveAccess::decide($this->request(
                projectVisibility: AccessLevel::Authenticated,
                reader: $link,
                path: $outsidePath,
            ));

            $this->assertFalse($outside->allowed, $outsidePath.' was served to a link scoped to one directory');
            $this->assertSame(AccessReason::ScopeMismatch, $outside->reason);
        }
    }

    /**
     * 🛑 P40-F31 (§9.4's `authz-011`): S1-01's hole under a policy whose rule
     * is satisfied by `{public}`.
     *
     * "Allow `{public}`" for every version is how an operator says "let the
     * lattice decide". The rule credits `public`, which carries no scope, so
     * the scope conjunct never ran; and S1-01's repair ran only without a
     * policy. A link issued for one page, or a token scoped to one version,
     * still raised its holder to `authenticated` and read every
     * `authenticated` version of the project.
     */
    public function test_a_rule_satisfied_by_public_lends_no_scoped_credential_its_level(): void
    {
        $this->assertSame(AccessReason::ScopeMismatch->value, AbuseCorpus::expect('authz-011'));

        $everybody = ReaderPolicy::of([
            new PolicyRule(
                id: null,
                position: 1,
                label: 'let the lattice decide',
                allow: true,
                requirement: Requirement::parse(['leaf' => 'public']),
            ),
        ]);

        foreach ([AccessLeaf::Share, AccessLeaf::Bearer] as $leaf) {
            $holder = $this->scopedReader($leaf, new CredentialScope(versionSlugs: ['v2'], pathPrefixes: ['/guide/onboarding/']));

            $inside = EffectiveAccess::decide($this->request(
                versionVisibility: AccessLevel::Authenticated,
                policy: $everybody,
                reader: $holder,
                path: '/guide/onboarding/day-one.html',
            ));

            $this->assertTrue($inside->allowed, $leaf->value.' inside its scope');
            $this->assertSame($leaf, $inside->satisfiedBy, 'the credential that admitted them is the one recorded');

            $outside = EffectiveAccess::decide($this->request(
                versionVisibility: AccessLevel::Authenticated,
                policy: $everybody,
                reader: $holder,
                path: '/admin/runbook.html',
            ));

            $this->assertFalse($outside->allowed, $leaf->value.' outside its scope read an authenticated version');
            $this->assertSame(AccessReason::ScopeMismatch, $outside->reason);
        }

        // §12.3's conditional still holds: a public page needs no link at all.
        $public = EffectiveAccess::decide($this->request(
            policy: $everybody,
            reader: $this->scopedReader(AccessLeaf::Share, new CredentialScope(pathPrefixes: ['/guide/onboarding/'])),
            path: '/admin/runbook.html',
        ));

        $this->assertTrue($public->allowed);
        $this->assertSame(AccessLeaf::Public, $public->satisfiedBy);
    }

    /** The same hole for a reader token "issued for `/api/`". */
    public function test_a_bearer_scope_must_cover_the_path_without_a_reader_policy(): void
    {
        $token = $this->scopedReader(AccessLeaf::Bearer, new CredentialScope(pathPrefixes: ['/api']));

        $covered = EffectiveAccess::decide($this->request(
            versionVisibility: AccessLevel::Authenticated,
            reader: $token,
            path: '/api/v1.html',
        ));
        $outside = EffectiveAccess::decide($this->request(
            versionVisibility: AccessLevel::Authenticated,
            reader: $token,
            path: '/guide/intro.html',
        ));

        $this->assertTrue($covered->allowed);
        $this->assertSame(AccessLeaf::Bearer, $covered->satisfiedBy);
        $this->assertFalse($outside->allowed);
        $this->assertSame(AccessReason::ScopeMismatch, $outside->reason);
    }

    /**
     * §12.3's conditional survives the fix: the scope applies only when the
     * admission rests on the scoped credential. A link holder reading a
     * public page needs no link, and a member holding one is not narrowed to it.
     */
    public function test_without_a_policy_a_scope_binds_only_a_reader_who_needs_it(): void
    {
        $scope = new CredentialScope(versionSlugs: ['v1']);

        $publicPage = EffectiveAccess::decide($this->request(
            reader: $this->scopedReader(AccessLeaf::Share, $scope),
        ));

        $this->assertTrue($publicPage->allowed, 'a public page refused because a link did not cover it');

        $member = new ReaderContext(
            level: AccessLevel::Members,
            satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Binding, AccessLeaf::Share],
            credentialPresented: true,
            subject: 'member-with-a-link',
            scopes: [AccessLeaf::Share->value => $scope],
        );

        $membersVersion = EffectiveAccess::decide($this->request(
            versionVisibility: AccessLevel::Members,
            reader: $member,
        ));

        $this->assertTrue($membersVersion->allowed, 'a member was narrowed to a link they did not need');
        $this->assertSame(AccessLeaf::Binding, $membersVersion->satisfiedBy);
    }

    /**
     * Two scoped credentials, each judged on its own scope: either may admit
     * on its own ground, and neither widens the other.
     */
    public function test_without_a_policy_each_scoped_leaf_is_judged_on_its_own_scope(): void
    {
        $both = new ReaderContext(
            level: AccessLevel::Authenticated,
            satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Share, AccessLeaf::Bearer],
            credentialPresented: true,
            subject: 'link-and-token',
            scopes: [
                AccessLeaf::Share->value => new CredentialScope(pathPrefixes: ['/guide']),
                AccessLeaf::Bearer->value => new CredentialScope(pathPrefixes: ['/api']),
            ],
        );

        $api = EffectiveAccess::decide($this->request(projectVisibility: AccessLevel::Authenticated, reader: $both, path: '/api/v1.html'));
        $guide = EffectiveAccess::decide($this->request(projectVisibility: AccessLevel::Authenticated, reader: $both, path: '/guide/intro.html'));
        $blog = EffectiveAccess::decide($this->request(projectVisibility: AccessLevel::Authenticated, reader: $both, path: '/blog/post.html'));

        $this->assertSame([true, AccessLeaf::Bearer], [$api->allowed, $api->satisfiedBy]);
        $this->assertSame([true, AccessLeaf::Share], [$guide->allowed, $guide->satisfiedBy]);
        $this->assertSame([false, AccessReason::ScopeMismatch], [$blog->allowed, $blog->reason]);
    }

    /**
     * 🛑 And the conditional half: a reader whose **stronger** leaf satisfied
     * the requirement is not held to a scope they did not need.
     *
     * The first implementation of `Requirement::satisfyingLeaf()` tested each
     * leaf kind with a null binding id, which reported `binding` for a reader
     * who had in fact only satisfied `share` — and §12.3's conjunct being
     * conditional meant the scope check was then skipped. That is a widening,
     * and this is the case that would catch it.
     */
    public function test_a_reader_is_judged_on_the_strongest_satisfying_leaf(): void
    {
        /*
         * The rule admits either a specific binding or a share link. The reader
         * holds a session for a DIFFERENT binding and a share link scoped to
         * `/v1`. Only the share leaf satisfies, so the scope must apply.
         */
        $policy = ReaderPolicy::of([
            new PolicyRule(
                id: null,
                position: 1,
                label: 'employees or a link',
                allow: true,
                requirement: Requirement::parse(['any' => [
                    ['leaf' => 'binding', 'driver' => 'oidc', 'binding_id' => 'binding-A'],
                    ['leaf' => 'share', 'driver' => 'shared_link'],
                ]]),
            ),
        ]);

        $reader = new ReaderContext(
            level: AccessLevel::Authenticated,
            satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Binding, AccessLeaf::Share],
            // 🛑 A session for binding B, not the binding the rule names.
            satisfiedBindings: ['binding-B'],
            credentialPresented: true,
            scope: new CredentialScope(pathPrefixes: ['/v1']),
            subject: 'subject',
        );

        $decision = EffectiveAccess::decide($this->request(policy: $policy, reader: $reader, path: '/v2/secret.html'));

        $this->assertFalse(
            $decision->allowed,
            '🛑 the share link is the satisfying leaf, so its scope must apply',
        );
        $this->assertSame(AccessReason::ScopeMismatch, $decision->reason);

        // And with the binding the rule names, the share scope is irrelevant.
        $employee = new ReaderContext(
            level: AccessLevel::Authenticated,
            satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Binding, AccessLeaf::Share],
            satisfiedBindings: ['binding-A'],
            credentialPresented: true,
            scope: new CredentialScope(pathPrefixes: ['/v1']),
            subject: 'subject',
        );

        $allowed = EffectiveAccess::decide($this->request(policy: $policy, reader: $employee, path: '/v2/secret.html'));

        $this->assertTrue($allowed->allowed);
        $this->assertSame(AccessLeaf::Binding, $allowed->satisfiedBy);
    }

    /**
     * 🛑 §8.12.23's `deny_status`, with its authenticated-only constraint.
     *
     * > "A per-project `deny_status='403'` MUST be available for
     * > **authenticated** principals only, never anonymous."
     *
     * A 403 to an anonymous request confirms the resource exists, and the
     * project's own preference is not permitted to override that — the project
     * does not bear the consequence.
     */
    public function test_deny_status_403_is_for_authenticated_principals_only(): void
    {
        $this->assertSame('404', AbuseCorpus::expect('authz-006'), 'RM-738: the corpus case this test proves');

        $anonymous = EffectiveAccess::decide($this->request(
            versionVisibility: AccessLevel::Restricted,
            reader: ReaderContext::anonymous(),
            denyStatus: 403,
        ));

        $this->assertSame(404, $anonymous->status, '🛑 §8.12.23: never 403 for an anonymous reader');

        $member = EffectiveAccess::decide($this->request(
            versionVisibility: AccessLevel::Restricted,
            reader: ReaderContext::member('subject'),
            denyStatus: 403,
        ));

        $this->assertSame(403, $member->status);

        // And a project that did not configure it gets 404 either way.
        $default = EffectiveAccess::decide($this->request(
            versionVisibility: AccessLevel::Restricted,
            reader: ReaderContext::member('subject'),
        ));

        $this->assertSame(404, $default->status);
    }

    /**
     * 🛑 §8.12.23 permits a 401 in exactly two cases and this asserts both,
     * plus the much larger case where it does not.
     */
    public function test_a_401_is_permitted_in_exactly_two_cases(): void
    {
        // (a) a credential was presented and rejected.
        $rejected = EffectiveAccess::decide($this->request(
            versionVisibility: AccessLevel::Members,
            reader: new ReaderContext(credentialPresented: true, credentialRejected: true),
        ));

        $this->assertSame(401, $rejected->status);
        $this->assertSame(AccessReason::CredentialRejected, $rejected->reason);
        $this->assertTrue($rejected->mayChallenge());

        // (b) the resource's existence is already public.
        $publicExistence = EffectiveAccess::decide($this->request(
            versionVisibility: AccessLevel::Members,
            reader: ReaderContext::anonymous(),
            existencePublic: true,
        ));

        $this->assertSame(401, $publicExistence->status);
        $this->assertSame(AccessReason::AuthenticationRequired, $publicExistence->reason);

        /*
         * 🛑 And the default: "In every other case, including an anonymous
         * non-interactive request for a resource whose existence is private,
         * the response is the project's `deny_status` with **no**
         * `WWW-Authenticate` header." The header is the disclosure — it tells
         * a crawler there is something here to authenticate for.
         */
        $private = EffectiveAccess::decide($this->request(
            projectVisibility: AccessLevel::Members,
            reader: ReaderContext::anonymous(),
        ));

        $this->assertSame(404, $private->status);
        $this->assertFalse($private->mayChallenge(), '🛑 no challenge for a resource whose existence is private');
    }

    /**
     * 🛑 §8.12.21's fail-closed search gate: stale index, no answer.
     *
     * > "a project's search MUST be **disabled** while its search generation
     * > lags its policy generation"
     *
     * And it is the one place the surface axis changes an answer, which is what
     * makes that axis real rather than decorative.
     */
    public function test_search_is_disabled_while_its_generation_lags(): void
    {
        $stale = EffectiveAccess::decide($this->request(
            surface: AccessSurface::Search,
            policyGeneration: 7,
            searchGeneration: 6,
        ));

        $this->assertFalse($stale->allowed);
        $this->assertSame(AccessReason::SearchGenerationStale, $stale->reason);

        // The other three surfaces read the live rows and are unaffected.
        foreach ([AccessSurface::Proxy, AccessSurface::Download, AccessSurface::Addons] as $surface) {
            $this->assertTrue(
                EffectiveAccess::decide($this->request(
                    surface: $surface,
                    policyGeneration: 7,
                    searchGeneration: 6,
                ))->allowed,
                $surface->value.' does not read the index and must be unaffected',
            );
        }

        // Caught up, and search answers again.
        $this->assertTrue(
            EffectiveAccess::decide($this->request(
                surface: AccessSurface::Search,
                policyGeneration: 7,
                searchGeneration: 7,
            ))->allowed,
        );
    }

    /**
     * 🛑 The stale gate keeps its reason for an anonymous reader of a project
     * whose existence is public, the commonest search there is.
     *
     * It used to become an `authentication_required` challenge there, because
     * a refusal without its own status is one. The record then named the
     * wrong cause, and §8.12.23's 401 is for content that "requires
     * authentication": a stale index is refused to everyone.
     */
    public function test_a_stale_search_is_refused_as_stale_and_never_challenged(): void
    {
        $stale = EffectiveAccess::decide($this->request(
            surface: AccessSurface::Search,
            policyGeneration: 7,
            searchGeneration: 6,
            existencePublic: true,
        ));

        $this->assertFalse($stale->allowed);
        $this->assertSame(AccessReason::SearchGenerationStale, $stale->reason);
        $this->assertSame(503, $stale->status, 'search is off until the reindex lands');
        $this->assertFalse($stale->mayChallenge(), 'signing in cannot bring an index up to date');
    }

    /**
     * 🛑 §8.12.19: "A degraded binding MUST **deny** with a branded 503 … never
     * fall back to another provider, never to public."
     *
     * 503 rather than 404, because this is an outage and an operator must be
     * able to tell it from a policy refusal. Asserted on a **public** project,
     * which is the case where falling back to public would look harmless.
     */
    public function test_a_degraded_binding_denies_with_503_and_never_falls_back(): void
    {
        $decision = EffectiveAccess::decide($this->request(
            projectVisibility: AccessLevel::Public,
            versionVisibility: AccessLevel::Public,
            bindingDegraded: true,
        ));

        $this->assertFalse($decision->allowed);
        $this->assertSame(503, $decision->status);
        $this->assertSame(AccessReason::BindingDegraded, $decision->reason);
    }

    /**
     * 🛑 §8.1.5: under single-origin mode every request is decided as the
     * public's, so what the public may read is served to everyone.
     */
    public function test_single_origin_serves_what_the_public_may_read(): void
    {
        $decision = EffectiveAccess::decide($this->request(
            reader: ReaderContext::member('reader-1'),
            publicOnly: true,
        ));

        $this->assertTrue($decision->allowed);
        $this->assertSame(AccessReason::Allowed, $decision->reason);
    }

    /**
     * 🛑 §8.1.5: and anything else is refused with its own reason and the
     * project's deny status, whatever the reader presented. The reader here
     * is a member, who would be allowed on the same request without the
     * flag; that is the credential the mode cannot protect.
     */
    public function test_single_origin_refuses_what_only_a_credential_would_open(): void
    {
        $members = fn (bool $publicOnly): AccessRequest => $this->request(
            projectVisibility: AccessLevel::Members,
            versionVisibility: AccessLevel::Members,
            reader: ReaderContext::member('reader-1'),
            denyStatus: 404,
            publicOnly: $publicOnly,
        );

        $this->assertTrue(EffectiveAccess::decide($members(false))->allowed, 'the member is allowed without the flag');

        $decision = EffectiveAccess::decide($members(true));

        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessReason::SingleOrigin, $decision->reason);
        $this->assertSame(404, $decision->status);
        $this->assertSame(AccessLevel::Members, $decision->required);
    }

    /**
     * 🛑 §8.12.19 still holds in single-origin mode: a degraded binding is an
     * outage and is reported as one, not as a refusal of private content.
     */
    public function test_single_origin_reports_a_degraded_binding_as_the_outage(): void
    {
        $decision = EffectiveAccess::decide($this->request(
            bindingDegraded: true,
            publicOnly: true,
        ));

        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessReason::BindingDegraded, $decision->reason);
        $this->assertSame(503, $decision->status);
    }

    /**
     * 🛑 A shadow rule is recorded and never enforced, in both directions.
     *
     * It must not allow, and — the easier one to get wrong — it must not
     * **consume the first-match slot**, which would deny everything behind it.
     */
    public function test_a_shadow_rule_is_recorded_and_never_enforced(): void
    {
        $decision = EffectiveAccess::decide($this->request(
            policy: ReaderPolicy::of([
                new PolicyRule(
                    id: null,
                    position: 1,
                    label: 'proposed: lock the guide down',
                    allow: false,
                    requirement: Requirement::parse(['leaf' => 'public']),
                    shadow: true,
                ),
                $this->publicRule(position: 2),
            ]),
        ));

        $this->assertTrue($decision->allowed, '🛑 a shadow rule must not consume the first-match slot');
        $this->assertSame(2, $decision->rule?->position);
        $this->assertSame(1, $decision->shadowRule?->position, 'and it is recorded');
    }

    /** §8.12.6's `not_before` / `not_after` window, over the passed-in clock. */
    public function test_a_rule_outside_its_window_does_not_match(): void
    {
        $rule = $this->publicRule(notBefore: 2_000, notAfter: 3_000);

        foreach ([1_999 => false, 2_000 => true, 2_999 => true, 3_000 => false] as $now => $matches) {
            $decision = EffectiveAccess::decide($this->request(
                policy: ReaderPolicy::of([$rule]),
                now: $now,
            ));

            $this->assertSame($matches, $decision->allowed, 'at '.$now);
        }
    }

    /**
     * 🛑 §8.12.9's segment boundary: `/internal` does not cover
     * `/internal-notes`.
     *
     * The same mistake §18.8 records on the routing side — a mount at `api`
     * must not match `apiary/…` — and here the two directions of the error are
     * "a reader sees a page they may not" and "a reader is refused a page they
     * may". Neither is visible to an operator reading their own policy, because
     * the policy says `/internal`.
     */
    public function test_a_path_rule_matches_on_a_segment_boundary(): void
    {
        $policy = ReaderPolicy::of([
            new PolicyRule(
                id: null,
                position: 1,
                label: 'the internal section',
                allow: false,
                requirement: Requirement::parse(['leaf' => 'public']),
                pathPrefixes: ['/internal'],
            ),
            $this->publicRule(position: 2),
        ]);

        foreach (['/internal' => false, '/internal/x.html' => false, '/internal-notes/x.html' => true, '/internals.html' => true] as $path => $allowed) {
            $this->assertSame(
                $allowed,
                EffectiveAccess::decide($this->request(policy: $policy, path: $path))->allowed,
                $path,
            );
        }
    }

    // ---------------------------------------------------------------- helpers

    /** A reader whose only identity is one scoped credential, as a driver would build it. */
    private function scopedReader(AccessLeaf $leaf, CredentialScope $scope): ReaderContext
    {
        return new ReaderContext(
            level: AccessLevel::Authenticated,
            satisfiedLeaves: [AccessLeaf::Public, $leaf],
            credentialPresented: true,
            subject: $leaf->value.'-holder',
            scopes: [$leaf->value => $scope],
        );
    }

    private function request(
        AccessLevel $projectVisibility = AccessLevel::Public,
        AccessLevel $versionVisibility = AccessLevel::Public,
        string $mountExposure = 'inherit',
        ?ReaderPolicy $policy = null,
        ?ReaderContext $reader = null,
        string $path = '/guide/intro.html',
        AccessSurface $surface = AccessSurface::Proxy,
        ?AccessLevel $componentMinAccess = null,
        int $denyStatus = 404,
        int $now = 2_500,
        int $policyGeneration = 0,
        int $searchGeneration = 0,
        bool $existencePublic = false,
        bool $bindingDegraded = false,
        bool $publicOnly = false,
    ): AccessRequest {
        return new AccessRequest(
            projectId: str_repeat("\x22", 16),
            projectVisibility: $projectVisibility,
            versionVisibility: $versionVisibility,
            mountExposure: $mountExposure,
            policy: $policy ?? ReaderPolicy::absent(),
            reader: $reader ?? ReaderContext::anonymous(),
            versionSlug: 'v2',
            componentCeiling: $componentMinAccess === null
                ? ComponentCeiling::none()
                : ComponentCeiling::of($componentMinAccess),
            path: $path,
            surface: $surface,
            denyStatus: $denyStatus,
            now: $now,
            policyGeneration: $policyGeneration,
            searchGeneration: $searchGeneration,
            existencePublic: $existencePublic,
            bindingDegraded: $bindingDegraded,
            publicOnly: $publicOnly,
        );
    }

    /** @param list<string> $versionSlugs */
    private function publicRule(
        int $position = 1,
        array $versionSlugs = [],
        ?int $notBefore = null,
        ?int $notAfter = null,
    ): PolicyRule {
        return new PolicyRule(
            id: null,
            position: $position,
            label: 'everybody',
            allow: true,
            requirement: Requirement::parse(['leaf' => 'public']),
            versionSlugs: $versionSlugs,
            publicCacheMode: true,
            notBefore: $notBefore,
            notAfter: $notAfter,
        );
    }

    /**
     * @param  array<string, mixed>  $requirement
     * @param  list<string>  $versionSlugs
     * @param  list<string>  $pathPrefixes
     */
    private function rule(array $requirement, array $versionSlugs = [], array $pathPrefixes = [], bool $networkOnly = false): PolicyRule
    {
        return new PolicyRule(
            id: null,
            position: 1,
            label: 'the rule under test',
            allow: true,
            requirement: Requirement::parse($requirement, $networkOnly),
            versionSlugs: $versionSlugs,
            pathPrefixes: $pathPrefixes,
        );
    }

    /** @param list<string> $versionSlugs */
    private function bindingRule(int $position = 1, array $versionSlugs = []): PolicyRule
    {
        return new PolicyRule(
            id: null,
            position: $position,
            label: 'signed-in readers',
            allow: true,
            requirement: Requirement::parse(['leaf' => 'binding', 'driver' => 'oidc']),
            versionSlugs: $versionSlugs,
        );
    }
}
