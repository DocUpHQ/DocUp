<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Access;

use App\Models\Project;
use App\Models\ProjectVersion;

/**
 * "Could an anonymous reader read this version?", asked of §12.3's function.
 *
 * 🛑 **Assembly here, judgement in {@see EffectiveAccess}** — the same
 * division {@see ReaderGate} draws, and the reason this class exists at all.
 * §4.3/7 and §12.3 make that function the sole call site for a reader access
 * decision, enforced by an architecture test on the `app/Access` path, so a
 * caller outside this namespace cannot ask the question directly. Which is
 * right: §8.21.4's static exporter is exactly the kind of caller that would
 * otherwise write `visibility === 'public'` twice and get it wrong.
 *
 * The exporter's first draft wrote the decision itself, as `$project->
 * visibility === 'public' && $version->visibility === 'public'`. That
 * expression gives the right answer for a project with no reader policy and
 * the wrong one as soon as there is a policy at all: §12.3's function is a
 * conjunction of five things, and a `ReaderPolicy` rule can both grant
 * anonymous read to a version whose column says `restricted` and deny one
 * whose column says `public`. A hand-written lattice therefore disagrees with
 * the gate exactly on the projects whose operator took the trouble to
 * configure access — and it disagrees silently, because the cases where the
 * two agree are the ones anybody writes a test for.
 *
 * ## 🛑 Not a fast path, and not a substitute for the gate
 *
 * §8.12.14 forbids "a public fast path that bypasses an authorisation decision
 * on a cached `is_public` flag", and this class must never become one. It is
 * for **batch** questions off the serving path — "which versions may I write
 * into a static bundle", "which may appear in an index" — where the alternative
 * is the caller inventing a lattice. A request serving bytes still goes through
 * {@see ReaderGate}, which supplies the mount, the component ceiling and the
 * §20.3 decision-log row that none of those batch questions has.
 *
 * Nothing is logged here, deliberately: an export asks this once per version
 * and §20.3's log is a record of reader requests, not of an operator's export.
 */
final readonly class PublicReadability
{
    public function __construct(private ReaderPolicies $policies = new ReaderPolicies) {}

    /**
     * Whether an anonymous reader would be allowed at the version root.
     *
     * The mount exposure is `inherit` and resolved inside the function, which
     * {@see AccessRequest} requires: `inherit` means "take the project's
     * value", and resolving it out here would be a caller deciding one of
     * §12.3's conjuncts. There is no mount in a static bundle anyway.
     *
     * @param  ComponentCeiling  $componentCeiling  🛑 §8.7.7's ceiling of the
     *                                              component whose files the
     *                                              caller would export. Required
     *                                              (B-02, Phase 40): an export
     *                                              is every page at once, so a
     *                                              `restricted` primary
     *                                              component on a public
     *                                              project would otherwise be
     *                                              written into the public
     *                                              bundle that serving refuses
     *                                              page by page.
     * @param  string  $path  relative to the version root; the default asks
     *                        about the version as a whole
     */
    public function anonymousMayRead(
        Project $project,
        ProjectVersion $version,
        ComponentCeiling $componentCeiling,
        string $path = '/',
    ): bool {
        return $this->decide($project, $version, $componentCeiling, $path)->allowed;
    }

    /**
     * The whole decision, for a caller that wants to report the reason.
     *
     * Returned rather than reduced to a boolean because "skipped: this version
     * is members-only" and "skipped: a policy rule requires a group" are
     * different things for an operator reading an export manifest, and
     * {@see AccessDecision::$reason} already names them.
     *
     * @param  ComponentCeiling  $componentCeiling  as for {@see self::anonymousMayRead()}
     * @param  string  $path  relative to the version root
     */
    public function decide(
        Project $project,
        ProjectVersion $version,
        ComponentCeiling $componentCeiling,
        string $path = '/',
    ): AccessDecision {
        return EffectiveAccess::decide(new AccessRequest(
            projectId: (string) $project->id,
            /*
             * The models already cast these to the enum, so taking the value
             * directly is the one read of one fact. An `AccessLevel::from((string) ...)`
             * here — the first draft — is a string cast of an enum, which PHP
             * refuses outright: a nice failure mode for once.
             */
            projectVisibility: $project->visibility,
            versionVisibility: $version->visibility,
            mountExposure: 'inherit',
            policy: $this->policies->forProject((string) $project->id, (int) $project->authz_epoch),
            reader: ReaderContext::anonymous(),
            versionSlug: $version->slug,
            componentCeiling: $componentCeiling,
            language: $version->language,
            path: $path,
            // The clock is read here and never inside the pure function, which
            // is what keeps its decision table exact.
            now: time(),
            policyGeneration: (int) $project->authz_epoch,
        ));
    }
}
