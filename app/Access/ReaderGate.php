<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Access;

use App\Auth\AccessLevel;
use App\Metrics\Sli;
use App\Metrics\Stopwatch;
use App\Serving\SnapshotMount;
use App\Serving\SnapshotVersion;

/**
 * What the four surfaces of §8.12.21 call: load the policy, decide, record.
 *
 * 🛑 **This is not a second decision and must never become one.** Everything
 * about *whether* a reader may read is {@see EffectiveAccess}; this class
 * assembles that function's inputs from the routing snapshot and writes the
 * outcome to §20.3's log. The division is the same one §12.3 draws between
 * `narrows` (a constraint) and `permits` (a decision), and the same one Phase
 * 16 drew when it put `MountExposure` beside the lattice rather than inside it:
 * assembly here, judgement there, and an architecture test that fails if
 * judgement leaks out.
 *
 * So there is no branch in this class on a visibility, a level or a rule. If a
 * future change wants one, it belongs in the function.
 *
 * ## 🛑 Why every request pays for this
 *
 * §8.12.14: "There MUST be **no public fast path** that bypasses an
 * authorisation decision on a cached `is_public` flag. A stale read in the
 * unsafe direction serves private bytes with no decision at all, which is a
 * worse class of bug than a stale allow for an already-authorised reader."
 *
 * A public project therefore takes the same path as a private one. It is
 * affordable because it has to be: the policy comes from one query cached on
 * the authz epoch, the decision is pure, and the log write is an insert that
 * cannot fail the request.
 */
final readonly class ReaderGate
{
    /**
     * The decision header's name — §17's "the decision header".
     *
     * 🛑 On the `X-DocUp-` family §7.4 strips from every inbound request, so a
     * reader cannot forge one and nothing downstream can mistake theirs for
     * DocUp's. {@see AccessDecision::header()} builds the value and says why a
     * denial carries one at all.
     */
    public const string DECISION_HEADER = 'X-DocUp-Decision';

    /**
     * @param  Stopwatch|null  $stopwatch  §15.1's authorisation SLI. Nullable
     *                                     and defaulted so the gate can still be
     *                                     constructed by hand in a test without
     *                                     a container; the container resolves it
     *                                     in every other case.
     */
    public function __construct(
        private ReaderPolicies $policies,
        private ?Stopwatch $stopwatch = null,
    ) {}

    /**
     * Authorise one reader request against a resolved mount and version.
     *
     * @param  string  $path  normalised, relative to the version root
     * @param  ComponentCeiling  $componentCeiling  🛑 §8.7.7's ceiling from
     *                                              the published manifest,
     *                                              supplied **only** once the
     *                                              mount has matched — which
     *                                              is what "re-evaluated on
     *                                              every request after mount
     *                                              matching" means — or
     *                                              {@see ComponentCeiling::none()}
     *                                              when no component answers
     *                                              the path. Required, with no
     *                                              default (B-02, Phase 40): a
     *                                              caller that forgets it is a
     *                                              Larastan error and then a
     *                                              PHP one, never a decision
     *                                              made on four conjuncts.
     * @param  ReaderContext|null  $reader  🛑 null means anonymous, and in Phase
     *                                      21 it is always null: no reader
     *                                      identity exists until Phase 22
     *                                      builds `docs_sessions` and the grant
     *                                      handoff. The parameter is here so
     *                                      that phase changes where the context
     *                                      comes from and nothing about how it
     *                                      is used.
     * @param  int|null  $now  unix seconds; null reads the clock. The clock is
     *                         read **here** and never in the decision function,
     *                         which is what keeps that function pure and the
     *                         48-case table exact.
     */
    public function authorise(
        SnapshotMount $mount,
        SnapshotVersion $version,
        string $language,
        string $path,
        AccessSurface $surface,
        ComponentCeiling $componentCeiling,
        ?ReaderContext $reader = null,
        ?int $now = null,
        int $searchGeneration = 0,
    ): AccessDecision {
        $project = $mount->project;
        $now ??= time();
        $reader ??= ReaderContext::anonymous();

        /*
         * §15.1's authorisation SLI, over §9.2's span.
         *
         * 🛑 The decision only. `DecisionLog::record()` below is a database
         * write that §20.3 obliges and §9.2's 10 ms budget does not
         * cover: an operator who widened their retention would otherwise watch
         * their authorisation latency climb and go looking for a policy
         * problem. Timed here rather than in `decideFor()` because that method
         * is shared with `simulate()`, and §20.3 makes a simulation
         * deliberately not a reader request — so it leaves no row, and for the
         * same reason it leaves no observation.
         */
        $began = hrtime(true);

        $decision = $this->decideFor(
            $mount,
            $version,
            $language,
            $path,
            $surface,
            $componentCeiling,
            $reader,
            $now,
            $searchGeneration,
        );

        $this->stopwatch?->record(Sli::Authorisation, (hrtime(true) - $began) / 1_000_000_000);

        DecisionLog::record(
            decision: $decision,
            surface: $surface,
            organisationId: $project->organisationId,
            projectId: $project->id,
            versionId: $version->id,
            mountId: $mount->id,
            subject: $reader->subject,
            authzEpoch: $project->authzEpoch,
            now: $now,
            /*
             * §8.22.2's "binding id" and "policy generation" (D2-08): which
             * rule set decided, and through which of the reader's bindings.
             * Required by DecisionLog, so a caller cannot leave them out.
             */
            policyGeneration: $project->policyGeneration,
            readerBindings: $reader->satisfiedBindings,
            breakGlassGrantId: $reader->breakGlassId,
        );

        return $decision;
    }

    /**
     * 🛑 §8.12.25's simulator, answering the same question without being asked
     * by a reader.
     *
     * > "A **policy simulator** MUST exist in the UI: 'as this identity, on this
     * > URL — allow, by rule 7, satisfied by binding X'."
     *
     * §17's exit criterion for Phase 26a fixes how: "the same `EffectiveAccess`
     * call site, asserted by test, **not a reimplementation**". So this is not a
     * second decision and not a second assembly — it shares
     * {@see self::decideFor()} with {@see self::authorise()}, byte for byte,
     * and the private method is the whole of the sharing. An architecture test
     * asserts that neither this method nor `authorise()` constructs an
     * {@see AccessRequest} of its own, because a simulator that assembles its
     * own inputs is a simulator that can disagree with the live path — and the
     * one thing an operator needs from it is that it cannot.
     *
     * ## 🛑 The one difference: nothing is logged
     *
     * {@see self::anonymousMayRead()} already establishes the reason and the
     * precedent. §20.3's `access_decisions` is a record of **reader requests**,
     * read by incident reviews and by §8.12.22's containment probe. A
     * simulation is not a request: nobody was served, nothing left the
     * installation, and no reader did anything. Writing a row for one would put
     * an *allow* in the ninety-day trail attributed to a reader who never asked
     * — and because §20.3 stores only a keyed digest of the subject, that row
     * would be indistinguishable from a real one for ever. An audit trail that
     * cannot be trusted to mean what it says is worse than one that is missing
     * an entry.
     *
     * The simulation is still recorded — as an operator action, in the audit
     * trail, by {@see PolicySimulator} — which is where a thing an
     * operator did belongs.
     *
     * @param  string  $path  normalised, relative to the version root, in the
     *                        **mount-relative** space §12.3 writes
     *                        `path_patterns` against — the resolver's
     *                        `remainder`, exactly as the serving path passes it
     * @param  ComponentCeiling  $componentCeiling  §8.7.7's ceiling for the
     *                                              component that answers
     *                                              `$path`, as for
     *                                              {@see self::authorise()}.
     *                                              Required for the same
     *                                              reason: until Phase 40 the
     *                                              simulator passed none, and
     *                                              told an operator "allowed"
     *                                              for a page serving refused.
     * @param  int|null  $now  unix seconds; null reads the clock. An operator
     *                         asking "will this rule still allow it next week"
     *                         passes a future value, which is the whole reason
     *                         `not_before` and `not_after` are decision inputs
     *                         rather than a scheduled job.
     */
    public function simulate(
        SnapshotMount $mount,
        SnapshotVersion $version,
        string $language,
        string $path,
        AccessSurface $surface,
        ComponentCeiling $componentCeiling,
        ?ReaderContext $reader = null,
        ?int $now = null,
        int $searchGeneration = 0,
    ): AccessDecision {
        return $this->decideFor(
            $mount,
            $version,
            $language,
            $path,
            $surface,
            $componentCeiling,
            $reader ?? ReaderContext::anonymous(),
            $now ?? time(),
            $searchGeneration,
        );
    }

    /**
     * The one assembly of {@see EffectiveAccess}'s inputs on the model-shaped
     * path, shared by the live request and the simulation.
     *
     * 🛑 Private, and it has to be: the moment a caller outside this class can
     * build the request, "the same call site" stops being a structural fact and
     * becomes a convention. The two public methods differ only in what they do
     * with the answer.
     */
    private function decideFor(
        SnapshotMount $mount,
        SnapshotVersion $version,
        string $language,
        string $path,
        AccessSurface $surface,
        ComponentCeiling $componentCeiling,
        ReaderContext $reader,
        int $now,
        int $searchGeneration,
    ): AccessDecision {
        $project = $mount->project;

        return EffectiveAccess::decide(new AccessRequest(
            projectId: $project->id,
            /*
             * 🛑 Unrecognised lattice values resolve to the **strongest** level,
             * not the weakest. A column value this code has not been taught —
             * a future migration's fifth level, a hand-edited row — must deny,
             * because the alternative is serving private bytes on the strength
             * of a string nobody recognised.
             */
            projectVisibility: self::level($project->visibility),
            versionVisibility: self::level($version->visibility),
            mountExposure: $mount->mountExposure,
            policy: $this->policies->forProject($project->id, $project->authzEpoch),
            reader: $reader,
            versionSlug: $version->slug,
            componentCeiling: $componentCeiling,
            language: $language,
            path: $path,
            surface: $surface,
            denyStatus: $project->denyStatus,
            now: $now,
            policyGeneration: $project->policyGeneration,
            searchGeneration: $searchGeneration,
            /*
             * 🛑 §8.12.23's case (b), and **both** halves of it: a challenge is
             * permitted when "the resource's **existence is already public**,
             * because the project appears in the visibility-filtered index of
             * §8.2.7, and only its content requires authentication".
             *
             * 🛑 The first version read the project alone, and that is a
             * disclosure. A public project with a `members` version would then
             * answer 401 with a `WWW-Authenticate` header for that version —
             * confirming to anybody who guessed the slug that the version
             * exists. A private version is absent from the sitemap, the
             * flyout, `llms.txt` and search (§8.6.2), so its existence is
             * precisely what has **not** been disclosed.
             *
             * So the resource's existence is public when the project is public
             * **and** this version is. What remains for a challenge is the case
             * the requirement describes: otherwise-public content with a
             * guarded path inside it, where a reader can already see the
             * project and the version and only the page needs a credential.
             */
            existencePublic: $project->visibility === 'public' && $version->visibility === 'public',
        ));
    }

    /**
     * 🛑 §8.12.21's "authorised view", as a predicate the generated surfaces
     * can ask.
     *
     * > "Every privacy-sensitive derived surface MUST be generated from the
     * > **authorised** view: search index and API, sitemap, `robots.txt`,
     * > `llms.txt`, flyout, addons payload, file manifests, build logs and
     * > analytics."
     *
     * "Generated from the authorised view" is implemented literally: it asks
     * {@see EffectiveAccess} whether an **anonymous** reader may read the
     * resource, which is exactly the reader a sitemap, a `robots.txt` or an
     * `llms.txt` is written for. A generator that applied its own filter — a
     * `where('visibility', 'public')` and a hope — would be a second
     * authorisation path, and the first thing it would forget is that
     * §8.2.10's project visibility dominates the version's.
     *
     * 🛑 **Nothing is logged.** A generation pass makes one decision per
     * version per mount; §20.3's log is for reader requests, and writing
     * thousands of synthetic rows at every pointer flip would bury the
     * denials it exists to preserve.
     *
     * Takes stored strings rather than models, because the callers hold
     * Eloquent rows and this namespace must not depend on them.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string  $mountExposure  §10.5's lattice plus `inherit`
     * @param  ComponentCeiling  $componentCeiling  §8.7.7's ceiling of the
     *                                              component whose bytes the
     *                                              caller is about to serve or
     *                                              advertise. Phase 38 added it
     *                                              for the build-shipped
     *                                              generated files (L-10), and
     *                                              Phase 40 made it required
     *                                              (B-02): a caller asking about
     *                                              the version alone says so
     *                                              with
     *                                              {@see ComponentCeiling::none()}.
     */
    public function anonymousMayRead(
        string $projectId,
        string $projectVisibility,
        string $versionVisibility,
        string $mountExposure,
        string $versionSlug,
        int $authzEpoch,
        ComponentCeiling $componentCeiling,
        string $language = 'en',
        AccessSurface $surface = AccessSurface::Proxy,
        ?int $now = null,
    ): bool {
        return EffectiveAccess::decide(new AccessRequest(
            projectId: $projectId,
            projectVisibility: self::level($projectVisibility),
            versionVisibility: self::level($versionVisibility),
            mountExposure: $mountExposure,
            policy: $this->policies->forProject($projectId, $authzEpoch),
            reader: ReaderContext::anonymous(),
            versionSlug: $versionSlug,
            componentCeiling: $componentCeiling,
            language: $language,
            surface: $surface,
            now: $now ?? time(),
        ))->allowed;
    }

    /**
     * 🛑 §8.12.9's derived surfaces, decided link by link: may this reader be
     * shown each of these pages of one version?
     *
     * > "Path-scoped rules MUST be documented as **best-effort**: search,
     * > sitemap, `llms.txt`, flyout and manifests are filtered, but
     * > cross-references, anchors and titles inside one built HTML tree can
     * > still disclose."
     *
     * "Filtered" means what serving means. Until Phase 40 (C-02) every derived
     * surface asked about a version once, at its root, and a rule written with
     * `path_patterns` never matches the root — so search, the sitemap,
     * `llms.txt` and the addons navigation listed every page a path rule
     * protected, by title and by URL. Each link is now decided at its own path,
     * with the ceiling of the component that answers it, through the same
     * assembly {@see self::authorise()} uses.
     *
     * 🛑 **Nothing is logged**, for the reason {@see self::anonymousMayRead()}
     * gives: §20.3's log is a record of reader requests, and a search answer
     * or an addons payload that asked about a hundred links would bury the
     * denials the log exists to preserve under a hundred synthetic rows per
     * page view. The request that carried the surface is logged by its own
     * `authorise()` call.
     *
     * ## 🛑 A link is decided where a client will land, not as it is spelled
     *
     * A link is not a request. A browser removes dot segments before it asks,
     * so `guide/%2e%2e/internal/runbook/` is a request for
     * `internal/runbook/`; it drops tabs and newlines and reads a backslash as
     * a slash; and the same page can be spelled encoded or not. Deciding the
     * spelling would hand anybody who can write a navigation entry a way past
     * a `/internal` rule. So each link is resolved the way a client resolves
     * it, and decided in every spelling a client might send: it is readable
     * only when every one of them is. A link that leaves the version, or names
     * an origin, cannot be judged from this version's policy and is refused.
     *
     * ## Memoised by what can change the answer, for this call only
     *
     * The path reaches {@see EffectiveAccess} in exactly two places: rule
     * matching and a credential's scope, both of them {@see PathPrefix::covers()}
     * over literal prefixes. Two paths covered by the same prefixes, under the
     * same component ceiling, therefore get the same answer, and a sitemap of
     * two thousand links makes as many decisions as it has distinct
     * (prefixes, ceiling) pairs. The memo is a local array: it lives for one
     * call, for one reader, one version and one clock, and nothing outlives
     * it — so it is not a cached verdict in §8.12.14's sense.
     *
     * ## 🛑 The ceiling is asked per path, and it is required
     *
     * `$componentCeiling` answers §8.7.7's ceiling of the component that
     * answers a path — in practice `ManifestReader::ceilingForPath()` over the
     * version's published manifest — and it is asked once per spelling. It
     * has no default for B-02's reason: a surface that forgot it would list a
     * restricted component's pages to everybody its version admits.
     *
     * @param  string  $language  as the link's URL will carry it
     * @param  list<string>  $paths  links relative to the version root, as the
     *                               surface will show them: encoded or not,
     *                               with or without a query or a fragment
     * @param  \Closure(string): ComponentCeiling  $componentCeiling  see above
     * @param  ReaderContext|null  $reader  null means anonymous
     * @param  int|null  $now  unix seconds; null reads the clock
     * @param  int  $searchGeneration  §8.12.21's, for the search surface
     * @return array<string, bool> keyed by each link exactly as given. 🛑 Look
     *                             a link up rather than iterating the keys: PHP
     *                             turns a key such as `2024` into an integer.
     *
     * @throws \TypeError when `$componentCeiling` answers anything but a
     *                    {@see ComponentCeiling}
     */
    public function mayReadEach(
        SnapshotMount $mount,
        SnapshotVersion $version,
        string $language,
        array $paths,
        AccessSurface $surface,
        \Closure $componentCeiling,
        ?ReaderContext $reader = null,
        ?int $now = null,
        int $searchGeneration = 0,
    ): array {
        $project = $mount->project;
        $reader ??= ReaderContext::anonymous();
        $now ??= time();

        return self::eachLink(
            $paths,
            $componentCeiling,
            self::prefixesThatDecide($this->policies->forProject($project->id, $project->authzEpoch), $reader),
            /*
             * 🛑 {@see self::decideFor()}, the assembly the live request and
             * the simulator share, so a link is judged exactly as the request
             * for it will be.
             */
            fn (string $path, ComponentCeiling $ceiling): bool => $this->decideFor(
                $mount,
                $version,
                $language,
                $path,
                $surface,
                $ceiling,
                $reader,
                $now,
                $searchGeneration,
            )->allowed,
        );
    }

    /**
     * 🛑 {@see self::mayReadEach()} for the generated files, which are written
     * for an anonymous reader from stored rows (§8.11.6).
     *
     * The same question {@see self::anonymousMayRead()} asks of a version,
     * asked of each link of it. It takes stored strings for the same reason
     * that method does: the caller holds Eloquent rows, and this namespace must
     * not depend on them.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string  $mountExposure  §10.5's lattice plus `inherit`
     * @param  list<string>  $paths  links relative to the version root, as
     *                               {@see self::mayReadEach()} takes them
     * @param  \Closure(string): ComponentCeiling  $componentCeiling  as for
     *                                                                {@see self::mayReadEach()}
     * @return array<string, bool> keyed by each link exactly as given
     *
     * @throws \TypeError when `$componentCeiling` answers anything but a
     *                    {@see ComponentCeiling}
     */
    public function anonymousMayReadEach(
        string $projectId,
        string $projectVisibility,
        string $versionVisibility,
        string $mountExposure,
        string $versionSlug,
        int $authzEpoch,
        array $paths,
        \Closure $componentCeiling,
        string $language = 'en',
        AccessSurface $surface = AccessSurface::Proxy,
        ?int $now = null,
    ): array {
        $policy = $this->policies->forProject($projectId, $authzEpoch);
        $reader = ReaderContext::anonymous();
        $now ??= time();

        return self::eachLink(
            $paths,
            $componentCeiling,
            self::prefixesThatDecide($policy, $reader),
            /*
             * The request {@see self::anonymousMayRead()} builds, with the path
             * added — the one input that method has no use for.
             */
            static fn (string $path, ComponentCeiling $ceiling): bool => EffectiveAccess::decide(new AccessRequest(
                projectId: $projectId,
                projectVisibility: self::level($projectVisibility),
                versionVisibility: self::level($versionVisibility),
                mountExposure: $mountExposure,
                policy: $policy,
                reader: $reader,
                versionSlug: $versionSlug,
                componentCeiling: $ceiling,
                language: $language,
                path: $path,
                surface: $surface,
                now: $now,
            ))->allowed,
        );
    }

    /**
     * The shared walk of the two batch entry points: resolve, memoise, decide.
     *
     * @param  list<string>  $links
     * @param  \Closure(string): ComponentCeiling  $componentCeiling
     * @param  list<string>  $prefixes  every prefix whose coverage can change
     *                                  an answer
     * @param  \Closure(string, ComponentCeiling): bool  $decide
     * @return array<string, bool>
     */
    private static function eachLink(array $links, \Closure $componentCeiling, array $prefixes, \Closure $decide): array
    {
        $answers = [];
        $memo = [];

        foreach ($links as $link) {
            if (isset($answers[$link])) {
                continue;
            }

            $spellings = self::spellingsOf($link);
            $readable = $spellings !== null;

            foreach ($spellings ?? [] as $path) {
                $ceiling = self::ceilingAt($componentCeiling, $path);
                $key = self::signature($path, $prefixes, $ceiling);

                $memo[$key] ??= $decide($path, $ceiling);

                if (! $memo[$key]) {
                    $readable = false;

                    break;
                }
            }

            $answers[$link] = $readable;
        }

        return $answers;
    }

    /**
     * Every spelling under which a client may request the page a link names,
     * or null when the link cannot be judged from this version at all.
     *
     * 🛑 Null is a refusal, and every doubtful case is one. The resolution
     * follows the URL standard's parser for an http(s) URL, which is what a
     * browser and a crawler run: tabs and newlines removed, a backslash read
     * as a slash, `.` and `..` segments — `%2e` spelled either case counts as
     * a dot — removed against the segments before them. A link that climbs
     * above the version root lands in another version or another project, and
     * one with a scheme or a `//` authority lands on another origin; neither is
     * a page of this version, so neither can be judged by its policy.
     *
     * Then three spellings, because a path rule is a literal prefix compared
     * with the bytes a request arrives with: the link as resolved, the link
     * percent-decoded, and the decoded link percent-encoded segment by segment.
     * A rule written `/café` and a link spelled `caf%C3%A9/` must still meet.
     * A decoded spelling that grows a control character or a backslash is
     * refused rather than guessed at.
     *
     * @return list<string>|null
     */
    private static function spellingsOf(string $link): ?array
    {
        $path = str_replace(["\t", "\n", "\r"], '', $link);
        $path = str_replace('\\', '/', substr($path, 0, strcspn($path, '?#')));

        if (str_starts_with($path, '//') || preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*:#', $path) === 1) {
            return null;
        }

        $segments = [];
        $raw = explode('/', ltrim($path, '/'));
        $last = count($raw) - 1;

        foreach ($raw as $index => $segment) {
            $dots = strtolower($segment);

            if (in_array($dots, ['..', '.%2e', '%2e.', '%2e%2e'], true)) {
                if ($segments === []) {
                    return null;
                }

                array_pop($segments);
            } elseif ($dots !== '.' && $dots !== '%2e') {
                $segments[] = $segment;

                continue;
            }

            // A dot segment at the end names the directory it resolves to.
            if ($index === $last) {
                $segments[] = '';
            }
        }

        /*
         * An empty segment before the last, or a `%2F` inside one, is a path
         * §8.9.6 answers 400 before anything else runs. The link can never be
         * served, so it is not worth listing — and refusing it here means the
         * decoded spelling below has exactly the segments the link has.
         */
        if (in_array('', array_slice($segments, 0, -1), true) || stripos(implode('/', $segments), '%2f') !== false) {
            return null;
        }

        $resolved = implode('/', $segments);
        $decoded = rawurldecode($resolved);

        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $decoded) === 1) {
            return null;
        }

        $parts = explode('/', $decoded);

        if (in_array('.', $parts, true) || in_array('..', $parts, true)) {
            return null;
        }

        $encoded = implode('/', array_map(rawurlencode(...), $parts));

        return array_values(array_unique([$resolved, $decoded, $encoded]));
    }

    /**
     * Every prefix whose coverage of a path can change a decision for this
     * reader: each rule's, shadow rules included, and each of the reader's
     * credential scopes'.
     *
     * @return list<string>
     */
    private static function prefixesThatDecide(ReaderPolicy $policy, ReaderContext $reader): array
    {
        $prefixes = [];

        foreach ($policy->rules as $rule) {
            foreach ($rule->pathPrefixes as $prefix) {
                $prefixes[] = $prefix;
            }
        }

        foreach ([$reader->scope, ...array_values($reader->scopes)] as $scope) {
            foreach ($scope === null ? [] : $scope->pathPrefixes as $prefix) {
                $prefixes[] = $prefix;
            }
        }

        return array_values(array_unique($prefixes));
    }

    /**
     * What a path's answer depends on: which prefixes cover it, and under
     * which ceiling. Two paths with the same signature are the same decision.
     *
     * @param  list<string>  $prefixes
     */
    private static function signature(string $path, array $prefixes, ComponentCeiling $ceiling): string
    {
        $covered = '';

        foreach ($prefixes as $prefix) {
            $covered .= PathPrefix::covers($prefix, $path) ? '1' : '0';
        }

        $level = $ceiling->level();

        return ($level === null ? '-' : $level->value).':'.$covered;
    }

    /**
     * One path's ceiling, held to its type.
     *
     * 🛑 The declared return type is the check: a closure that answers null
     * or a level is a {@see \TypeError} here, not a decision made on four of
     * §12.3's five conjuncts.
     *
     * @param  \Closure(string): ComponentCeiling  $componentCeiling
     */
    private static function ceilingAt(\Closure $componentCeiling, string $path): ComponentCeiling
    {
        return $componentCeiling($path);
    }

    /**
     * A lattice value from a stored string, failing closed.
     *
     * `restricted` for an unrecognised value, which is the strongest level and
     * therefore the one no reader reaches without an explicit rule naming the
     * resource. See the note at the call site for why that direction.
     */
    private static function level(string $stored): AccessLevel
    {
        return AccessLevel::tryFrom($stored) ?? AccessLevel::Restricted;
    }

    /**
     * The headers a decision contributes to a response.
     *
     * 🛑 `WWW-Authenticate` appears **only** where §8.12.23 permits a
     * challenge, and {@see AccessDecision::mayChallenge()} is the one predicate
     * that decides it. §8.12.24 fixes the value: `Bearer realm="docup",
     * scope="docs:read"`.
     *
     * 🛑 And the decision header appears only where it cannot tell an
     * anonymous caller that something exists (S2-08):
     * {@see AccessDecision::concealsExistence()} decides, for every surface
     * that renders a decision through this method.
     *
     * @return array<string, string>
     */
    public static function headers(AccessDecision $decision): array
    {
        $headers = $decision->concealsExistence() ? [] : [self::DECISION_HEADER => $decision->header()];

        if ($decision->mayChallenge()) {
            $headers['WWW-Authenticate'] = 'Bearer realm="docup", scope="docs:read"';
        }

        return $headers;
    }
}
