<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Access;

use App\Auth\AccessLevel;

/**
 * 🛑 **One pure function, the sole call site for every reader access decision**
 * (§12.3, §4.3/7).
 *
 * > ```
 * > decision = DENY unless ALL of:
 * >   project.visibility permits                                (§8.2.10)
 * >   reader_policy first-match rule effect = allow             (§8.12.6)
 * >   project_version.visibility permits                        (§8.6.2)
 * >   domain_mount.mount_exposure permits   — narrow only       (§8.10.1)
 * >   component.min_access_snapshot permits — AFTER mount match (§8.7.7)
 * >   share/bearer scope covers (project, version, path)  if that was the
 * >                                                       satisfying leaf
 * > ```
 *
 * An architecture test asserts that nothing outside this namespace calls it and
 * that nothing anywhere else decides reader access. The argument is the one
 * §8.8.2 makes for `ArtifactIngestor` and §8.3.9 for `HardenedEgressClient`: a
 * second decision is not a duplication bug but an **unenforced** one. It gets
 * written in a hurry, for a download or a search filter or an addons payload,
 * by somebody who did not know this function existed — and it is the one that
 * does not consult the component ceiling, because the person writing it was
 * thinking about versions.
 *
 * ## Three properties, each load-bearing
 *
 * **Pure.** No database, no cache, no clock, no request. `now` is a parameter.
 * That is what makes {@see DecisionTable} able to assert the *entire* table:
 * every combination of the inputs the conjunction reads, 457,600 of them, in
 * about a second. A function reaching for I/O could only be sampled.
 *
 * **Blind to headers.** §8.12.23: "The denial outcome is decided by the
 * request's **authorisation state**, never by its `Accept` or `Sec-Fetch-*`
 * headers." {@see AccessRequest} and {@see ReaderContext} carry no headers, so
 * this is a property of the types rather than of anybody's discipline — and a
 * test greps this file for `Request`, `Accept` and `Sec-Fetch` to keep it that
 * way.
 *
 * **Conjunctive, in §12.3's own order, with a code per conjunct.** The order
 * does not change the allow/deny answer — a conjunction has no order — but it
 * decides *which* refusal is reported, and §8.12.25's simulator and
 * §8.12.22's doctor probe both need that. The one thing evaluated before the
 * conjunction is the reader's established level, because §12.3's
 * `restricted` rung is defined in terms of the rule that names the resource,
 * so the rule has to be matched before `permits` can be asked anything.
 */
final class EffectiveAccess
{
    /**
     * Decide one reader request.
     *
     * 🛑 The single call site. Everything about a reader's access to anything —
     * a page, a download, a search result, an addons payload — is this call.
     */
    public static function decide(AccessRequest $request): AccessDecision
    {
        /*
         * 🛑 §8.1.5, before anything else: under `DOCUP_UNSAFE_SINGLE_ORIGIN`
         * the installation MUST "mechanically force every project public".
         *
         * Without this, a single-origin installation would serve private documentation
         * behind reader credentials that §8.1.4 says it cannot protect, while the banner
         * says every project is public (A-01). So every request is decided as the public's
         * own: the reader, and any credential, session, link or break-glass
         * window it carries, is replaced by the anonymous reader. What the
         * public may read is served to everyone. Anything else is refused with
         * its own reason and the project's deny status, never a challenge.
         *
         * Refused rather than published. An installation that turns the flag on
         * with private projects in it does not publish them; it stops serving
         * them, and {@see \App\Projects\Projects::setVisibility()} refuses to
         * make anything private again while the flag is set.
         */
        if ($request->publicOnly) {
            $asThePublic = self::decide($request->asThePublic());

            if ($asThePublic->allowed || $asThePublic->reason === AccessReason::BindingDegraded) {
                return $asThePublic;
            }

            return self::denied(
                $request,
                AccessReason::SingleOrigin,
                self::strongestDemand($request),
                AccessLevel::Public,
                status: $request->denyStatus,
            );
        }

        /*
         * 🛑 §8.12.19, before anything else: "A degraded binding MUST **deny**
         * with a branded 503 naming the binding and linking to its health page
         * — never fall back to another provider, never to public."
         *
         * First because it is the one case where the answer does not depend on
         * the lattice at all: the installation cannot currently establish who
         * anybody is, so every answer it could give about identity would be
         * wrong. 503, not 404 — this is an outage and an operator must be able
         * to tell it from a policy refusal.
         */
        if ($request->bindingDegraded) {
            return self::denied(
                $request,
                AccessReason::BindingDegraded,
                $request->projectVisibility,
                $request->reader->level,
                status: 503,
            );
        }

        /*
         * 🛑 §8.12.21's fail-closed gate, and §10.8 gives it that word: "a
         * project's search MUST be **disabled** while the policy generation its
         * live index was built under lags the project's current
         * `policy_generation`" — the value arriving as `$searchGeneration` is
         * `projects.search_policy_generation`, not the reindex counter the
         * parameter is named after; the two are not on the same scale (§8.12.21, and
         * see {@see AccessRequest}).
         *
         * Before the lattice for the same reason: the index is a copy of
         * authorisation facts that are known to be out of date, so no decision
         * made from it can be trusted — including an allow that the live rows
         * would also have produced.
         *
         * 🛑 With its own status, as `BindingDegraded` has, so the refusal
         * keeps its reason. Without one, {@see self::denied()} turned it into
         * an `authentication_required` challenge for every anonymous reader
         * of a project whose existence is public, which is most of them. The
         * decision record then named the wrong cause, and §8.12.23 permits a
         * 401 only where "only its content requires authentication". Signing
         * in cannot bring a stale index up to date. 503 is the truth here:
         * search is off until the reindex lands.
         */
        if ($request->surface->requiresCurrentSearchGeneration()
            && $request->searchGeneration < $request->policyGeneration) {
            return self::denied(
                $request,
                AccessReason::SearchGenerationStale,
                $request->projectVisibility,
                $request->reader->level,
                status: 503,
            );
        }

        /*
         * §12.3's second conjunct, evaluated first because the rest needs its
         * answer. Matching is not satisfaction: the first rule whose selectors
         * match is *the* rule, and if its requirement is unsatisfied the answer
         * is deny — evaluation does not continue looking for a kinder rule
         * (§8.12.6, and the note on {@see PolicyRule::matches()}).
         */
        $rule = $request->policy->firstMatch(
            $request->versionSlug,
            $request->language,
            $request->path,
            $request->now,
        );

        $shadow = $request->policy->shadowMatch(
            $request->versionSlug,
            $request->language,
            $request->path,
            $request->now,
        );

        $satisfied = false;
        [$satisfiedBy, $outOfScope] = self::credited($request, $rule);
        $established = $request->reader->level;
        $establishedByRule = false;
        $publicCacheMode = false;

        /*
         * One narrowing, four consequences. Written as a block rather than as
         * four conditional expressions because every one of them is about the
         * same fact — the matched rule admits this reader — and three of them
         * had `$rule !== null` repeated in them before, which is noise around
         * the only interesting condition.
         */
        if ($rule !== null && $satisfiedBy !== null) {
            $satisfied = true;
            $publicCacheMode = $rule->publicCacheMode;

            /*
             * 🛑 §12.3's `restricted` rung, established here and nowhere else:
             * "only a reader satisfying an explicit allow rule naming this
             * component or version".
             *
             * This is what makes the fourth level mean something different
             * from `members`. A reader with the strongest possible identity
             * does not reach a `restricted` resource on identity alone — a
             * rule has to name it. So `restricted` is the level an operator
             * uses for the one directory that must be listed explicitly, and a
             * policy written with wildcards cannot reach it by accident.
             *
             * 🛑 And only for a reader who proved who they are (RM-427).
             * `{public}` is met by everybody and `{gate}` by everybody on a
             * network, so neither names a reader. Letting them establish
             * `restricted` made a rule for one version outrank all four
             * columns for an anonymous visitor, and §8.2.10's kill switch did
             * not stop them: "a project at `members` serves nothing publicly
             * however permissive a version or a reader-policy rule is".
             */
            if ($rule->namesResourceExplicitly() && $satisfiedBy->bearsIdentity()) {
                $established = AccessLevel::Restricted;
                $establishedByRule = true;
            }
        }

        // The strongest demand any applicable column makes, for the record and
        // for the decision header. Computed over all four because §12.3 makes
        // all four authoritative, and reported even when an earlier conjunct is
        // the one that refused.
        $required = self::strongestDemand($request);

        /*
         * 🛑 §8.12.20's break-glass read override.
         *
         * > "An installation-owner **break-glass** read override MUST exist
         * > behind MFA, step-up re-authentication and a mandatory reason,
         * > rate-limited to 3/hour, raising an operator alert and audited."
         *
         * Every one of those preconditions is {@see BreakGlass}'s; by the time
         * the grant reaches this function it has been opened, audited and
         * alerted, and all that is left is to honour it. So this is three lines
         * and the position of them is the interesting part.
         *
         * 🛑 **After** §8.12.19's degraded binding and §8.12.21's stale
         * search generation, which are therefore NOT overridable — and that is
         * deliberate rather than incidental. Neither is a policy refusal: one is
         * an outage, where the installation cannot establish who anybody is and
         * every answer about identity would be wrong, and the other is a
         * known-stale copy of authorisation facts, where an allow would be
         * served from data the live rows have already contradicted. There is
         * nothing there for an owner to override, and an override that worked
         * through them would turn "I cannot tell" into "yes".
         *
         * 🛑 **After the rule match**, so the decision can report which rule
         * *would* have decided. An operator reviewing a window wants "break-glass,
         * over rule 7" rather than "break-glass"; and {@see AccessDecision::header()}
         * gives them that for free.
         *
         * 🛑 **Before** §12.3's conjunction, which is the only placement
         * that makes the override mean anything: the lattice is exactly what the
         * owner is overriding.
         *
         * 🛑 And `rulePubliclyCacheable` is **false**, unconditionally.
         * §9.3.2 forbids a public cache directive on private content, and an
         * override's allow is the most private response this system produces —
         * a single cached copy would serve, to everybody, a document one person
         * was briefly permitted to read. The parameter is defaulted false, and
         * it is named here anyway so that nobody has to check the default.
         */
        if ($request->reader->breakGlassId !== null) {
            return new AccessDecision(
                allowed: true,
                reason: AccessReason::BreakGlass,
                status: 200,
                required: $required,
                /*
                 * 🛑 `Restricted`, because that is what the override confers
                 * and reporting the reader's own level would understate it. The
                 * decision log's "established" column answers "how much access
                 * did this request actually have", and an override has all of
                 * it.
                 */
                established: AccessLevel::Restricted,
                rule: $rule,
                /*
                 * 🛑 No satisfying leaf, and there must not be one: no
                 * credential admitted this request. Naming a leaf would record
                 * the override as though an identity had satisfied a
                 * requirement, which is the one thing §8.12.7's satisfiability
                 * invariant is about.
                 */
                satisfiedBy: null,
                rulePubliclyCacheable: false,
                shadowRule: $shadow,
            );
        }

        // ---- §12.3's conjunction, in §12.3's order ----

        // 1. project.visibility permits (§8.2.10) — the operator kill switch.
        if (! $request->projectVisibility->permittedBy($established)) {
            return self::denied($request, AccessReason::ProjectVisibility, $required, $established, $rule, $shadow);
        }

        // 2. reader_policy first-match rule effect = allow (§8.12.6).
        if ($request->policy->isEmpty()) {
            // 🛑 §8.12.19's zero-rule policy. Distinct from "no rule matched":
            // nobody has written a rule, which is a configuration state an
            // operator must be told about rather than a selector mistake.
            return self::denied($request, AccessReason::PolicyEmpty, $required, $established, null, $shadow);
        }

        if ($request->policy->exists) {
            if ($rule === null) {
                // §8.12.6's "policy default effect **deny**".
                return self::denied($request, AccessReason::PolicyDefaultDeny, $required, $established, null, $shadow);
            }

            if (! $rule->allow) {
                return self::denied($request, AccessReason::RuleDenied, $required, $established, $rule, $shadow);
            }

            if (! $satisfied) {
                return self::denied($request, AccessReason::RequirementUnsatisfied, $required, $established, $rule, $shadow);
            }
        }

        // 3. project_version.visibility permits (§8.6.2).
        if (! $request->versionVisibility->permittedBy($established)) {
            return self::denied($request, AccessReason::VersionVisibility, $required, $established, $rule, $shadow);
        }

        // 4. domain_mount.mount_exposure permits — narrow only, never widens.
        if (! $request->resolvedMountExposure()->permittedBy($established)) {
            return self::denied($request, AccessReason::MountExposure, $required, $established, $rule, $shadow);
        }

        /*
         * 5. component.min_access_snapshot permits — §8.7.7, re-checked AFTER
         * mount matching, which is why it is the fifth conjunct and not folded
         * into the others: the caller does not know which component answers a
         * path until the mount has matched, so this value arrives later than
         * the rest and the ordering in §12.3 reflects a real sequence.
         */
        if (! $request->componentCeiling->permits($established)) {
            return self::denied($request, AccessReason::ComponentMinAccess, $required, $established, $rule, $shadow);
        }

        /*
         * 6. share/bearer scope covers (project, version, path) — **if that was
         * the satisfying leaf**. §12.3's conditional, honoured literally: a
         * member who also happens to hold a share link is judged on the
         * stronger leaf, so the link's narrow scope is not applied to somebody
         * who did not need it.
         */
        if ($outOfScope) {
            return self::denied($request, AccessReason::ScopeMismatch, $required, $established, $rule, $shadow);
        }

        /*
         * 🛑 6, again, for an admission no scoped leaf was credited with
         * (S1-01, P40-F31, CWE-863).
         *
         * Without a policy, no rule names a satisfying leaf, so `$satisfiedBy`
         * is null and the block above never runs. Under a policy whose rule
         * is satisfied by an unscoped leaf — `{public}`, or `{gate}` under a
         * network rule — it names one that carries no scope, and the block
         * above does not run either. But the lattice can still admit a reader
         * on a scoped credential alone:
         * {@see \App\Auth\Providers\ProviderOutcome::toReaderContext()}
         * raises any identity-bearing leaf, `share` and `bearer` included, to
         * `authenticated`. Unchecked, a share link issued for `v2/guide/onboarding/`
         * on an `authenticated` project would read every version, path and mount of it,
         * and so would anyone it was forwarded to, whether the project has no policy or
         * a rule that allows `{public}`, which is how an operator says "let the lattice
         * decide" (P40-F31).
         *
         * Not where a rule naming the resource established `restricted`: that
         * level is the rule's, earned by the leaf it credited, and the reader's
         * own level never entered into it. A scoped leaf credited there is
         * checked above, on its own scope.
         *
         * §12.3's conditional, "if that was the satisfying leaf", still holds:
         * the scope applies only when the level that admitted the reader
         * **rests on** a scoped credential. A member holding a share link is
         * not narrowed to it, and a link holder reading a public page needs no
         * link at all.
         */
        $latticeLeaf = null;

        if (! $establishedByRule
            && ($satisfiedBy === null || ! $satisfiedBy->carriesScope())
            && self::restsOnScopedCredential($request->reader, $required)) {
            $latticeLeaf = self::coveringScopedLeaf($request);

            if ($latticeLeaf === null) {
                return self::denied($request, AccessReason::ScopeMismatch, $required, $established, $rule, $shadow);
            }
        }

        return new AccessDecision(
            allowed: true,
            reason: AccessReason::Allowed,
            status: 200,
            required: $required,
            established: $established,
            rule: $rule,
            /*
             * 🛑 No rule matched, so no requirement decided this — the lattice
             * did, on the reader's established level. What admitted them is
             * therefore the strongest leaf they actually hold, which is
             * `public` for an anonymous reader and `binding` for a member.
             *
             * 🛑 Not `AccessLeaf::Public` unconditionally: that is right only while every
             * reader is anonymous. {@see ReaderContext::strongestLeaf()} records what it
             * reports once a member has a session.
             */
            /*
             * 🛑 And where the admission rested on a scoped credential, that
             * credential is what admitted the reader, whatever leaf the rule
             * was satisfied by: it is the one whose scope was checked, and the
             * one an investigator reading §8.22.2's record needs named.
             */
            satisfiedBy: $latticeLeaf ?? $satisfiedBy ?? $request->reader->strongestLeaf(),
            /*
             * 🛑 §9.3.2's third input, and **two** conditions rather than one.
             *
             * The admitting rule must permit public caching — and a rule may
             * only permit it when its requirement is literally the public
             * terminal, refused at write time otherwise
             * ({@see ReaderPolicies::assertRuleStorable()}). A project with no
             * policy row permits it by default, which is how every public
             * project built before this phase keeps its edge caching.
             *
             * 🛑 **And the resource itself must demand nothing above
             * `public`.** The first version of this left that to
             * `CachePolicy`, whose three-way check would indeed have caught it
             * — the generated decision table is what found the difference:
             * case 33, a member reading a private version, reported
             * `rulePubliclyCacheable: true` on a decision about a resource at
             * `members`. The response was still private, because `CachePolicy`
             * intersects. But §9.3.2's own argument is that "private is the
             * default rather than the exception — so a fourth input added
             * later that somebody forgets to wire in makes responses private,
             * not public", and a field that reads `true` about a private
             * resource is a trap for the next caller. §8.12.21's derived
             * surfaces read the decision directly and never pass through
             * `CachePolicy` at all.
             */
            rulePubliclyCacheable: $required === AccessLevel::Public
                && (! $request->policy->exists || $publicCacheMode),
            shadowRule: $shadow,
        );
    }

    /**
     * Whether a lattice-only admission needs a scoped credential (S1-01).
     *
     * Works out the level the reader would hold with every share link and
     * bearer token taken away, then asks whether that level still meets the
     * demand. Only a reader session can establish `members`, and a session
     * is not scoped. An unscoped `{binding}` reaches `authenticated`. Without
     * either, the reader is back to `public`, because a `{gate}` bears no
     * identity (§8.12.17).
     */
    private static function restsOnScopedCredential(ReaderContext $reader, AccessLevel $required): bool
    {
        $unscoped = match (true) {
            $reader->level->order() >= AccessLevel::Members->order() => $reader->level,
            $reader->satisfies(AccessLeaf::Binding) => AccessLevel::Authenticated,
            default => AccessLevel::Public,
        };

        return ! $required->permittedBy($unscoped);
    }

    /**
     * The leaf that meets the matched rule's requirement, and whether that leaf
     * stops short of this page.
     *
     * 🛑 Conjunct 6 is asked here, inside the requirement, and not of whichever
     * leaf was credited afterwards (RM-431): a share link or a bearer token
     * counts as satisfied only where its own scope reaches this page. Asked
     * afterwards it went wrong both ways. A branch the reader had not met could
     * supply an unscoped leaf, and a link that stopped short was credited ahead
     * of a token that did not.
     *
     * @return array{0: AccessLeaf|null, 1: bool} the second is true only for a
     *                                            requirement met but for the
     *                                            scope, which conjunct 6 refuses
     *                                            by its own name
     */
    private static function credited(AccessRequest $request, ?PolicyRule $rule): array
    {
        if ($rule === null || ! $rule->allow) {
            return [null, false];
        }

        $covering = $rule->requirement->satisfyingLeaf(
            $request->reader,
            static fn (AccessLeaf $leaf): bool => self::scopeCovers($request, $leaf),
        );

        if ($covering !== null) {
            return [$covering, false];
        }

        $short = $rule->requirement->satisfyingLeaf($request->reader);

        return [$short, $short !== null];
    }

    /**
     * Whether the credential behind a scoped leaf reaches the page asked for.
     *
     * 🛑 `scopeFor($leaf)`, not `->scope`. One reader may present two scoped
     * credentials — a share link and a bearer token — and §12.3's conditional
     * is on the **satisfying** leaf, so the scope has to be looked up by it.
     * The single field read a scope the transport happened to store, which for
     * a reader holding a wide link and a narrow token judged them on the link
     * while the rule named the token. A scoped leaf with no scope reaches
     * nothing.
     */
    private static function scopeCovers(AccessRequest $request, AccessLeaf $leaf): bool
    {
        $scope = $request->reader->scopeFor($leaf);

        return $scope !== null
            && $scope->covers($request->projectId, $request->versionSlug, $request->path);
    }

    /**
     * The first scoped leaf whose own scope covers this request, or null.
     *
     * 🛑 Any one covering leaf is enough, and each leaf is judged on **its
     * own** scope ({@see ReaderContext::scopeFor()}). A reader holding a link
     * for `/guide/` and a token for `/api/` may read both, and neither one
     * widens the other.
     */
    private static function coveringScopedLeaf(AccessRequest $request): ?AccessLeaf
    {
        foreach (AccessLeaf::strongestFirst() as $leaf) {
            if (! $leaf->carriesScope() || ! $request->reader->satisfies($leaf)) {
                continue;
            }

            if (self::scopeCovers($request, $leaf)) {
                return $leaf;
            }
        }

        return null;
    }

    /**
     * The strongest level any of §12.3's four columns demands.
     *
     * 🛑 §8.12.8's intersection, on the read side: "Effective access … MUST be
     * the intersection of every applicable policy." On an ordered scale an
     * intersection of demands is the **maximum**, because a higher order is a
     * stronger demand — so `narrows()` picks the winner and nothing can widen
     * by being evaluated later.
     */
    private static function strongestDemand(AccessRequest $request): AccessLevel
    {
        $strongest = $request->projectVisibility;

        foreach ([
            $request->versionVisibility,
            $request->resolvedMountExposure(),
            $request->componentCeiling->level(),
        ] as $level) {
            if ($level !== null && $level->narrows($strongest)) {
                $strongest = $level;
            }
        }

        return $strongest;
    }

    /**
     * Whether a sign-in could lift this refusal, which is when case (b)'s
     * challenge is worth offering.
     *
     * A deny rule, an empty policy and a policy no rule of which matched
     * refuse every reader alike. Challenged, an anonymous reader was sent to
     * sign in for a 404 afterwards, and the decision log said
     * `authentication_required` for all three, so an operator could not tell
     * them apart for most of a public project's traffic (RM-789, B01-11).
     */
    private static function signingInCouldChange(AccessReason $reason): bool
    {
        return in_array($reason, [
            AccessReason::ProjectVisibility,
            AccessReason::VersionVisibility,
            AccessReason::MountExposure,
            AccessReason::ComponentMinAccess,
            AccessReason::RequirementUnsatisfied,
            AccessReason::ScopeMismatch,
        ], true);
    }

    /**
     * Build a denial, applying §8.12.23's and §8.12.24's status rules.
     *
     * One place, because the three rules interact and each of the three is a
     * 🛑 requirement. Spread across six return statements they would be six
     * chances to get the 403 condition wrong.
     */
    private static function denied(
        AccessRequest $request,
        AccessReason $reason,
        AccessLevel $required,
        AccessLevel $established,
        ?PolicyRule $rule = null,
        ?PolicyRule $shadow = null,
        ?int $status = null,
    ): AccessDecision {
        if ($status !== null) {
            return new AccessDecision(
                allowed: false,
                reason: $reason,
                status: $status,
                required: $required,
                established: $established,
                rule: $rule,
                shadowRule: $shadow,
            );
        }

        /*
         * 🛑 §8.12.23 permits a 401 in exactly two cases, and this is both of
         * them and nothing else:
         *
         * > "(a) a credential was presented and rejected — an expired, revoked
         * > or out-of-scope grant, bearer token or share cookie; or (b) the
         * > resource's **existence is already public**, because the project
         * > appears in the visibility-filtered index of §8.2.7, and only its
         * > content requires authentication."
         *
         * Case (b) is conditioned on the project's *existence* being public
         * rather than on the project being public — a public project with a
         * private version has public existence, and challenging for it
         * discloses nothing a reader could not already see in the index.
         */
        $challenge = $request->reader->credentialRejected
            || ($request->existencePublic && ! $request->reader->isAuthenticated() && self::signingInCouldChange($reason));

        if ($challenge) {
            return new AccessDecision(
                allowed: false,
                reason: $request->reader->credentialRejected
                    ? AccessReason::CredentialRejected
                    : AccessReason::AuthenticationRequired,
                status: 401,
                required: $required,
                established: $established,
                rule: $rule,
                challenge: true,
                shadowRule: $shadow,
            );
        }

        /*
         * 🛑 §8.12.23's `deny_status`, with its authenticated-only constraint:
         * "A per-project `deny_status='403'` MUST be available for
         * **authenticated** principals only, never anonymous, because the leak
         * register, audit reason codes and edge cacheability all key off this
         * distinction."
         *
         * So an anonymous reader gets 404 whatever the project configured. A
         * 403 to an anonymous request is a confirmation that the resource
         * exists, which is the one thing §8.2.2 and §8.2.7 are both built to
         * withhold — and the project's own preference is not permitted to
         * override it, because the project does not bear the consequence.
         */
        $status = $request->denyStatus === 403 && $request->reader->isAuthenticated() ? 403 : 404;

        return new AccessDecision(
            allowed: false,
            reason: $reason,
            status: $status,
            required: $required,
            established: $established,
            rule: $rule,
            shadowRule: $shadow,
        );
    }
}
