<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Access;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\AccessLevel;
use App\Auth\Providers\Bindings;
use App\Domains\DomainRefused;
use App\Domains\SharedOrigin;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Readers\SignInMethods;
use App\Serving\SnapshotProject;
use App\Support\Invalidation;
use App\Support\Uuid;
use App\Versions\VersionOperations;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The one place a reader policy is read or written (§8.12.6, §8.12.7, §8.12.8).
 *
 * 🛑 **Every refusal in §8.12 is a write-time refusal, and they are all here.**
 * §8.12.7 says "MUST reject **at write time**" in as many words, and the reason
 * is that {@see EffectiveAccess} is pure and trusts its input: a tree that
 * reached the table unvalidated would force the decision function to be
 * defensive on every request, which is both slower and — worse — a second place
 * the policy lives.
 *
 * 🛑 **An architecture test asserts that nothing else reads the policy
 * tables.** §17's Phase 21 exit criterion: "The architecture test fails when a
 * second class reads the policy tables." The argument is §8.12.21's: every
 * derived surface — search, sitemap, `llms.txt`, flyout, addons, manifests —
 * has to be "generated from the **authorised** view", and a second reader of
 * `reader_policy_rules` is a second interpretation of first-match-wins. The
 * first one somebody writes will iterate the rules looking for an allow,
 * because that reads naturally and is not what the policy language means.
 */
final readonly class ReaderPolicies
{
    /**
     * §10.6: "a hard cap of 50 rules per project."
     *
     * Far lower than §8.11.2's 500 redirect rules, and the asymmetry is the
     * point: a redirect set is a migration history that grows forever, while an
     * access policy is a thing an operator has to be able to read and be sure
     * about. §8.12.25 requires a simulator precisely because people get this
     * wrong at far fewer than fifty rules.
     */
    public const int MAX_RULES_PER_PROJECT = 50;

    /** How long a loaded policy may sit in the cache, inside its epoch key. */
    private const int CACHE_SECONDS = 300;

    /**
     * Every rule for a project, in position order, from **one** query, cached
     * on the authz epoch.
     *
     * 🛑 Keyed on the epoch rather than purged, which is what gives §8.12.15 its
     * bound: "revoking a session or editing a policy takes effect on the **next
     * request**". A bump addresses a different key, so there is no window in
     * which a stale policy can be read — and no purge to fail.
     *
     * 🛑 `DB::table`, not the model, for the two reasons recorded on
     * `Redirects::setFor()`: the serving path has no current organisation and
     * cannot have one (a request is a hostname and a path), so §8.2.1's global
     * scope would raise; and hydrating models with casts and events spends the
     * request budget on objects this closure throws away.
     *
     * 🛑 `$uncached` for a caller inside a transaction that may yet roll back
     * (RM-229). What that transaction reads includes its own uncommitted
     * writes, and the epoch it has bumped is a number the next committed
     * bump will reuse once it rolls back, since the bump is `authz_epoch + 1`
     * on the row. Cached, the policy it read would be served to readers under
     * that epoch: rules that never existed. Read and never stored is the only
     * safe answer there.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  bool  $uncached  read the rows as this connection sees them, and cache nothing
     */
    public function forProject(string $projectId, int $authzEpoch, bool $uncached = false): ReaderPolicy
    {
        /** @var array{exists: bool, allow_network_only: bool, epoch: int, rules: list<array<string, mixed>>} $cached */
        $cached = $uncached ? $this->load($projectId) : Cache::remember(
            'authz:policy:'.Uuid::toText($projectId).':'.$authzEpoch,
            self::CACHE_SECONDS,
            fn (): array => $this->load($projectId),
        );

        if ($cached['exists'] !== true) {
            return ReaderPolicy::absent();
        }

        $rules = [];

        foreach ($cached['rules'] as $row) {
            $rules[] = $this->hydrate($row);
        }

        return ReaderPolicy::of(
            $rules,
            /*
             * 🛑 Cast, never read raw: a cache read returns
             * whatever the driver made of the value — the array store returns
             * what it was given and Redis returns what it serialised, and a
             * boolean that came back as the string "1" would make `is_bool`
             * false and a strict comparison wrong. The whole payload is
             * normalised on the way out for that reason.
             */
            allowNetworkOnlyAccess: (bool) $cached['allow_network_only'],
            epoch: (int) $cached['epoch'],
        );
    }

    /**
     * Create a project's policy row.
     *
     * 🛑 One per project, enforced by a UNIQUE index, because §8.12.8 depends
     * on there being nowhere else for a policy to live: "a collection holds no
     * policy of its own … so a widening inheritance flag would have nothing to
     * inherit from".
     *
     * @param  bool  $allowNetworkOnlyAccess  §8.12.7's audited escape. 🛑 The
     *                                        caller is the UI, which §8.12.7
     *                                        requires to flag it weak; the audit
     *                                        record is written here so it cannot
     *                                        be set silently.
     *
     * @throws PolicyRefused
     * @throws DomainRefused §8.10.20, when the write would split a shared hostname (RM-229)
     */
    public function createFor(Project $project, bool $allowNetworkOnlyAccess = false, ?string $actorId = null): string
    {
        $id = Uuid::v7();

        DB::transaction(function () use ($id, $project, $allowNetworkOnlyAccess, $actorId): void {
            DB::table('reader_policies')->insert([
                'id' => $id,
                'organisation_id' => $project->organisation_id,
                'project_id' => $project->id,
                'fail_mode' => 'closed',
                'default_effect' => 'deny',
                'allow_network_only_access' => $allowNetworkOnlyAccess,
                'epoch' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->settle(
                $project,
                'reader_policy.created',
                $actorId,
                ['network_only' => $allowNetworkOnlyAccess ? '1' : '0'],
            );
        });

        return $id;
    }

    /**
     * 🛑 §12.3: the path rules a mount at this path re-scopes (C-19).
     *
     * > "`reader_policy_rules.path_patterns` are expressed relative to a
     * > component mount. Changing a mount prefix therefore invalidates
     * > dependent path rules and MUST require re-confirmation."
     *
     * A rule depends on a mount when one of its prefixes lies inside the
     * mount's path or contains it, on a version and language the rule
     * selects: moving the mount moves what that prefix covers. A prefix over
     * the whole version (`/`) does not depend on any mount, because it covers
     * the mount wherever it sits.
     *
     * Read from the tables as they are now, not from the cached policy: a
     * caller holding a project model loaded before the last policy write
     * would otherwise ask under its stale epoch and be told about the rules
     * as they were, which is the fail-open direction.
     *
     * @param  string  $mountPath  canonical and non-empty (§8.7.3), no
     *                             leading slash
     * @return list<string> rule ids, UUID text, in policy order
     */
    public function rulesDependingOnMount(Project $project, ProjectVersion $version, string $mountPath): array
    {
        $loaded = $this->load((string) $project->id);
        $mountPrefix = '/'.$mountPath;
        $dependent = [];

        foreach ($loaded['rules'] as $row) {
            $rule = $this->hydrate($row);

            if ($rule->versionSlugs !== [] && ! in_array($version->slug, $rule->versionSlugs, true)) {
                continue;
            }

            if ($rule->languages !== [] && ! in_array($version->language, $rule->languages, true)) {
                continue;
            }

            foreach ($rule->pathPrefixes as $prefix) {
                if (PathPrefix::covers($prefix, '/')) {
                    continue;
                }

                if (PathPrefix::covers($mountPrefix, $prefix) || PathPrefix::covers($prefix, $mountPrefix)) {
                    // A stored rule always has an id. One without could not
                    // be named to re-confirm it, so this refuses rather than
                    // letting the change through unconfirmed.
                    $dependent[] = $rule->id ?? throw new \LogicException('a stored path rule has no id');

                    break;
                }
            }
        }

        return $dependent;
    }

    /**
     * Add a rule, refusing everything §8.12 refuses at write time.
     *
     * @param  array<string, mixed>  $requirement  the raw tree, validated here
     * @param  list<string>  $versionSlugs
     * @param  list<string>  $languages
     * @param  list<string>  $pathPatterns  🛑 §12.3: "expressed **relative to a
     *                                      component mount**. Changing a mount
     *                                      prefix therefore invalidates
     *                                      dependent path rules and MUST
     *                                      require re-confirmation." The
     *                                      re-confirmation is enforced where a
     *                                      mount changes (`Mounts`, C-19,
     *                                      through
     *                                      {@see self::rulesDependingOnMount()});
     *                                      what is enforceable here is that the
     *                                      pattern is a literal prefix and not
     *                                      a regex.
     *
     * @throws PolicyRefused
     * @throws DomainRefused §8.10.20, when the write would split a shared hostname (RM-229)
     */
    public function addRule(
        Project $project,
        string $label,
        bool $allow,
        array $requirement,
        array $versionSlugs = [],
        array $languages = [],
        array $pathPatterns = [],
        bool $publicCacheMode = false,
        ?bool $listedOverride = null,
        bool $shadow = false,
        ?int $position = null,
        ?int $grantTtlSeconds = null,
        ?string $actorId = null,
    ): string {
        $policy = DB::table('reader_policies')->where('project_id', $project->id)->first(['id', 'allow_network_only_access']);

        if ($policy === null) {
            throw PolicyRefused::of(
                RequirementRejection::Malformed,
                'the project has no reader policy; create one first',
            );
        }

        $policyId = (string) $policy->id;

        $existing = DB::table('reader_policy_rules')->where('policy_id', $policyId)->count();

        if ($existing >= self::MAX_RULES_PER_PROJECT) {
            throw PolicyRefused::of(
                RequirementRejection::TooManyRules,
                self::MAX_RULES_PER_PROJECT.' rules is the cap for one project (§10.6)',
            );
        }

        $parsed = Requirement::parse($requirement, (bool) $policy->allow_network_only_access);

        $this->assertRuleStorable($parsed, $pathPatterns, $publicCacheMode);

        if ($position === null) {
            // `max()` is null on an empty table and mixed to the analyser, so
            // the narrowing is explicit: the first rule takes position 1.
            $highest = DB::table('reader_policy_rules')->where('policy_id', $policyId)->max('position');

            $position = (is_numeric($highest) ? (int) $highest : 0) + 1;
        }

        if (DB::table('reader_policy_rules')->where('policy_id', $policyId)->where('position', $position)->exists()) {
            throw PolicyRefused::of(
                RequirementRejection::DuplicatePosition,
                'position '.$position.' is taken; first-match-wins cannot resolve a tie',
            );
        }

        $id = Uuid::v7();

        DB::transaction(function () use ($id, $project, $policyId, $position, $label, $versionSlugs, $languages, $pathPatterns, $allow, $parsed, $grantTtlSeconds, $publicCacheMode, $listedOverride, $shadow, $actorId): void {
            DB::table('reader_policy_rules')->insert([
                'id' => $id,
                'organisation_id' => $project->organisation_id,
                'policy_id' => $policyId,
                'position' => $position,
                'label' => $label,
                // Already lists by declared type, so no `array_values` — JSON would
                // otherwise encode a gapped array as an object and the reader would
                // get a shape its own type annotation forbids.
                'version_selector' => json_encode(['slugs' => $versionSlugs, 'languages' => $languages]),
                'path_patterns' => json_encode($pathPatterns),
                'effect' => $allow ? 'allow' : 'deny',
                'requirement' => json_encode($parsed->toArray()),
                'grant_ttl_seconds' => $grantTtlSeconds,
                'cache_mode' => $publicCacheMode ? 'public' : 'private',
                'listed_override' => $listedOverride,
                'shadow' => $shadow,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            /*
             * 🛑 §8.6.3 (RM-448): a rule that keeps anybody out is a
             * "non-public access rule", so a branch this public project
             * discovers from now on is not born public.
             */
            if (! $allow || ! $parsed->isPublicTerminal()) {
                DB::table('projects')->where('id', $project->id)->update(['has_ever_been_guarded' => true]);
            }

            $this->settle($project, 'reader_policy_rule.created', $actorId, [
                'rule' => Uuid::toText($id),
                'position' => (string) $position,
                'effect' => $allow ? 'allow' : 'deny',
            ]);
        });

        return $id;
    }

    /**
     * 🛑 §12.3 / §8.12.8's narrowing-only override, refused at write time.
     *
     * > "`mount_exposure` MUST satisfy `narrows(mount_exposure,
     * > project.visibility)`; a write that would not is refused (§8.12.8)."
     *
     * §17's exit criterion asks for both directions: "A per-domain override
     * that would widen access is rejected; one that narrows is accepted."
     *
     * 🛑 This duplicates no logic. `App\Collections\MountExposure` holds the
     * same refusal for the collection-membership path, where the rejection
     * vocabulary is `CollectionRejection`; both call the one relation on
     * {@see AccessLevel}, which is where §12.3 puts it ("one relation rather
     * than three mappings"). What must never be duplicated is the *relation* —
     * and it is not.
     *
     * @throws PolicyRefused
     */
    /**
     * 🛑 Every project whose reader policy has **no rules**, for §8.12.19's
     * red banner.
     *
     * > "A zero-rule policy MUST deny with a red banner."
     *
     * The **denial** needs no code: §10.6 makes `reader_policies.default_effect`
     * a single-valued `ENUM('deny')`, so a policy with no rules denies
     * everything by construction. What was missing is anybody being *told*, and
     * telling them is a read of the policy tables — which is why it is here.
     * This class is their sole reader (asserted by the architecture suite),
     * because first-match-wins has exactly one reading and a second query is a
     * second reading.
     *
     * 🛑 Across every organisation, and deliberately: an installation
     * operator asking "is anything misconfigured" is asking about the
     * installation. The caller spans the scope; this method does the counting.
     *
     * @return list<string> project slugs, sorted
     */
    /**
     * Remove one rule from a project's policy.
     *
     * 🛑 Through {@see self::settle()} like every other policy write: the
     * authorisation epoch moves, so every reader decision cached under the old
     * rule set is re-made on its next request, and the removal is audited. A
     * removed `allow` narrows access and a removed `deny` widens it; both are
     * a change in who can read, and neither may wait for a cache to expire.
     *
     * @param  string  $ruleId  raw 16 bytes
     * @return bool whether the project's policy held that rule
     *
     * @throws DomainRefused §8.10.20, when the write would split a shared hostname (RM-229)
     */
    public function removeRule(Project $project, string $ruleId, ?string $actorId = null): bool
    {
        $policyId = DB::table('reader_policies')->where('project_id', $project->id)->value('id');

        if (! is_string($policyId)) {
            return false;
        }

        return DB::transaction(function () use ($project, $policyId, $ruleId, $actorId): bool {
            $removed = DB::table('reader_policy_rules')
                ->where('policy_id', $policyId)
                ->where('id', $ruleId)
                ->delete();

            if ($removed === 0) {
                return false;
            }

            $this->settle($project, 'reader_policy_rule.deleted', $actorId, ['rule' => Uuid::toText($ruleId)]);

            return true;
        });
    }

    /**
     * 🛑 Whether renaming a version to `$to` would put it under a rule it is
     * not under today, or put another version under one of its rules (RM-432).
     *
     * Rules name versions by slug, so whoever chooses a version's slug can
     * choose its rules. Renaming needs `project.update`, and changing who may
     * read needs `project.visibility.update`. {@see VersionOperations::rename()}
     * refuses a rename this answers true for, unless the caller holds both.
     */
    public function renameWouldChangeAccess(ProjectVersion $version, string $to): bool
    {
        foreach ($this->rulesReaching($version) as ['slugs' => $slugs, 'languages' => $languages]) {
            $names = in_array($version->slug, $slugs, true);

            if (in_array($to, $slugs, true) !== $names && ($names === false || $this->otherLanguageHas($version, $to, $languages))) {
                return true;
            }
        }

        return false;
    }

    /**
     * 🛑 Keep every rule that names a version on that version when its slug
     * changes (§12.3, RM-432). Called inside the rename's transaction.
     *
     * A rule matches a stored slug. Left alone, "`partners` needs a sign-in"
     * matched nothing once the version was `partners-2026`, and the next rule,
     * "everything else is open", served it to everybody.
     *
     * The old slug stays in the rule as well where another language still uses
     * it, because one rule covers `en/v2` and `fr/v2` together.
     *
     * @param  string  $from  the slug the version had; `$version` already has the new one
     */
    public function followRename(ProjectVersion $version, string $from, ?string $actorId = null): void
    {
        $project = $version->project;

        if (! $project instanceof Project) {
            return;
        }

        foreach ($this->rulesReaching($version, lock: true) as ['id' => $id, 'slugs' => $slugs, 'languages' => $languages]) {
            if (! in_array($from, $slugs, true)) {
                continue;
            }

            $kept = $this->otherLanguageHas($version, $from, $languages)
                ? $slugs
                : array_filter($slugs, static fn (string $slug): bool => $slug !== $from);
            $now = array_values(array_unique([...$kept, $version->slug]));

            DB::table('reader_policy_rules')->where('id', $id)->update([
                'version_selector' => json_encode(['slugs' => $now, 'languages' => $languages]),
                'updated_at' => now(),
            ]);

            $this->settle($project, 'reader_policy_rule.version_renamed', $actorId, [
                'rule' => Uuid::toText($id),
                'from' => $from,
                'to' => $version->slug,
            ]);
        }
    }

    /**
     * The stored rules that name any version and could name this one: those
     * with a slug list, for its language or for every language.
     *
     * @return list<array{id: string, slugs: list<string>, languages: list<string>}>
     */
    private function rulesReaching(ProjectVersion $version, bool $lock = false): array
    {
        $rows = DB::table('reader_policy_rules as r')
            ->join('reader_policies as p', 'p.id', '=', 'r.policy_id')
            ->where('p.project_id', $version->project_id)
            ->orderBy('r.position')
            ->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())
            ->get(['r.id', 'r.version_selector']);

        $rules = [];

        foreach ($rows as $row) {
            $selector = json_decode(is_string($row->version_selector) ? $row->version_selector : '', true);
            $slugs = self::strings(is_array($selector) ? ($selector['slugs'] ?? []) : []);
            $languages = self::strings(is_array($selector) ? ($selector['languages'] ?? []) : []);

            if ($slugs !== [] && ($languages === [] || in_array($version->language, $languages, true))) {
                $rules[] = ['id' => (string) $row->id, 'slugs' => $slugs, 'languages' => $languages];
            }
        }

        return $rules;
    }

    /** @param  list<string>  $languages  the rule's own; empty means every language */
    private function otherLanguageHas(ProjectVersion $version, string $slug, array $languages): bool
    {
        return ProjectVersion::query()
            ->where('project_id', $version->project_id)
            ->where('slug', $slug)
            ->where('language', '!=', $version->language)
            ->when($languages !== [], static fn ($query) => $query->whereIn('language', $languages))
            ->exists();
    }

    /**
     * The bindings the rule for a page asks for by name, in the rule's order.
     *
     * Not a decision: {@see SignInMethods} uses it to choose where
     * to send a reader who has to sign in, when a project has more than one way.
     *
     * @return list<string> UUID text
     */
    public function bindingsNamedAt(SnapshotProject $project, string $versionSlug, string $language, string $path): array
    {
        $rule = $this->forProject($project->id, $project->authzEpoch)->firstMatch($versionSlug, $language, $path, time());

        return $rule?->requirement->bindingIds() ?? [];
    }

    /**
     * Whether this project already has a rule with this exact label, uncached.
     *
     * 🛑 Deliberately bypasses {@see forProject()}'s cache, for the same
     * reason {@see Bindings::idForName()} exists: a
     * cached policy cannot answer whether a rule is present *now*, and a
     * caller standing one up idempotently gets "absent" from a stale view and
     * appends a duplicate. §10.6 caps rules per project, so a provisioner that
     * appended on every run would eventually refuse for a reason that had
     * nothing to do with the operator.
     *
     * §12.3 reserves these tables to this namespace for reads as well as
     * writes, so the lookup belongs here.
     *
     * @param  Project|string  $project  the project, or its id as raw 16 bytes
     */
    public function hasRuleLabelled(Project|string $project, string $label): bool
    {
        $projectId = $project instanceof Project ? $project->id : $project;

        return DB::table('reader_policy_rules as r')
            ->join('reader_policies as p', 'p.id', '=', 'r.policy_id')
            ->where('p.project_id', $projectId)
            ->where('r.label', $label)
            ->exists();
    }

    /**
     * Every project that has a reader policy, for §8.12.22's nightly linter.
     *
     * 🛑 Here rather than in the command, and §17's Phase 21 exit criterion is
     * why: "the architecture test fails when a second class reads the policy
     * tables". The reason that invariant exists is §8.12.6's first-match-wins —
     * "not what anybody writes by accident" — and the discipline is worth more
     * than the three lines it costs. {@see self::projectsWithNoRules()} is the
     * same shape, for `doctor`.
     *
     * Returns the four facts the linter needs and nothing else: it loads each
     * policy through {@see self::forProject()} anyway, so handing it rows would
     * be a second decode of the selectors.
     *
     * @param  string|null  $projectId  raw 16 bytes to narrow to one project
     * @return list<array{id: string, organisation_id: string, slug: string, authz_epoch: int}>
     */
    public function projectsWithAPolicy(?string $projectId = null): array
    {
        $query = DB::table('reader_policies')
            ->join('projects', 'projects.id', '=', 'reader_policies.project_id')
            ->whereNull('projects.deleted_at')
            ->select([
                'projects.id',
                'projects.organisation_id',
                'projects.slug',
                'projects.authz_epoch',
            ])
            ->orderBy('projects.slug');

        if ($projectId !== null) {
            $query->where('projects.id', $projectId);
        }

        $projects = [];

        foreach ($query->get() as $row) {
            $projects[] = [
                'id' => (string) $row->id,
                'organisation_id' => (string) $row->organisation_id,
                'slug' => is_string($row->slug) ? $row->slug : '?',
                'authz_epoch' => (int) $row->authz_epoch,
            ];
        }

        return $projects;
    }

    /**
     * Every live project whose policy has no rule in force, for `doctor`.
     *
     * 🛑 §8.12.19's zero-rule policy denies everybody rather than falling back
     * to public, so this is a configuration state an operator has to be told
     * about by name — a project nobody can read looks identical to a project
     * nobody has published.
     *
     * A rule in force is enforced, not shadow, and not past its `not_after`:
     * a policy whose only rules are shadow or expired denies everybody just
     * as completely, and was not listed, while a deleted project's empty
     * policy was (RM-789, B02-16).
     *
     * @return list<string> project slugs
     */
    public function projectsWithNoRules(): array
    {
        $slugs = [];
        $now = now()->format('Y-m-d H:i:s.v');

        $rows = DB::table('reader_policies')
            ->join('projects', 'projects.id', '=', 'reader_policies.project_id')
            ->whereNull('projects.deleted_at')
            ->whereNotExists(static fn ($inForce) => $inForce
                ->from('reader_policy_rules')
                ->whereColumn('reader_policy_rules.policy_id', 'reader_policies.id')
                ->where('reader_policy_rules.shadow', false)
                ->where(static fn ($live) => $live->whereNull('reader_policy_rules.not_after')->orWhere('reader_policy_rules.not_after', '>', $now)))
            ->orderBy('projects.slug')
            ->get(['projects.slug']);

        foreach ($rows as $row) {
            $slugs[] = is_string($row->slug) ? $row->slug : '?';
        }

        return $slugs;
    }

    /**
     * 🛑 §8.12.8: a mount's exposure may narrow its project's visibility and
     * never widen it. `inherit` takes the project's value, so it passes.
     *
     * @param  string  $mountExposure  an access level's value, or `inherit`
     *
     * @throws PolicyRefused when the exposure would widen the visibility
     */
    public function assertOverrideNarrows(string $mountExposure, AccessLevel $projectVisibility): void
    {
        $mount = AccessLevel::tryFrom($mountExposure);

        if ($mount === null) {
            // `inherit`, which takes the project's value and so widens nothing.
            return;
        }

        if (! $mount->narrows($projectVisibility)) {
            throw PolicyRefused::of(
                RequirementRejection::ExposureWidens,
                '🛑 '.$mountExposure.' would widen '.$projectVisibility->value.' (§8.12.8)',
            );
        }
    }

    /**
     * The write-time invariants that are about a rule rather than its tree.
     *
     * @param  list<string>  $pathPatterns
     *
     * @throws PolicyRefused
     */
    private function assertRuleStorable(Requirement $requirement, array $pathPatterns, bool $publicCacheMode): void
    {
        foreach ($pathPatterns as $pattern) {
            PathPrefix::assertLiteral($pattern);
        }

        /*
         * 🛑 §9.3.2, as data rather than as code. `cache_mode = 'public'` is the
         * third input to the single three-way public check, so a rule that
         * demanded a credential and declared itself publicly cacheable would
         * put a private response in a shared cache — the exact failure the
         * architecture test around `CachePolicy` exists to prevent, arriving
         * through a form instead of through a commit.
         *
         * Permitted only on the literal public terminal, which is the same
         * strictness §8.12.7 applies for its own exception.
         */
        if ($publicCacheMode && ! $requirement->isPublicTerminal()) {
            throw PolicyRefused::of(
                RequirementRejection::PublicCacheModeNeedsPublicTerminal,
                '🛑 §9.3.2: only a rule whose requirement is literally {"leaf":"public"} may be publicly cacheable',
            );
        }

        $this->assertBindingLeavesAgree($requirement);
    }

    /**
     * 🛑 §8.12.17's classification, checked against the **referenced
     * binding** and not only against a declared `driver`.
     *
     * {@see Requirement::validateLeaf()} already refuses
     * `{"leaf": "binding", "driver": "ip_allowlist"}` — that is corpus case
     * `authz-004`. It cannot refuse `{"leaf": "binding", "binding_id": "<an
     * ip_allowlist binding>"}`, because the driver type is a database row and a
     * requirement is a value object parsed on the serving path, where
     * {@see EffectiveAccess} must issue no queries.
     *
     * 🛑 **Corpus case `provider-009` pins this check.** Without it, such a rule
     * fails *closed* — a gate records no binding id at read time, so the rule admits
     * nobody — but failing
     * closed silently is the configuration mistake §8.12.7's family of
     * write-time refusals exists to prevent: the rule reads as "signed in via
     * the office allowlist" and in fact denies everybody, and the operator's
     * only evidence is readers reporting a 404.
     *
     * A binding id naming no row is **not** refused here. A rule may legitimately
     * be written before its binding exists, or outlive one an operator removed,
     * and §8.12.19 already makes a *referenced* binding undeletable — so the
     * only reachable case is a rule written ahead of its binding, which denies
     * until the binding appears and discloses nothing meanwhile.
     *
     * @throws PolicyRefused
     */
    private function assertBindingLeavesAgree(Requirement $requirement): void
    {
        foreach ($requirement->bindingLeaves() as $pair) {
            $id = Uuid::tryToBytes($pair['binding_id']);

            if ($id === null) {
                throw PolicyRefused::of(
                    RequirementRejection::Malformed,
                    'binding_id is not a UUID',
                );
            }

            /*
             * The query builder, not a model, so §8.2.1's global scope does not
             * apply — which is what this lookup needs: an installation-scoped
             * binding has a NULL `organisation_id` and a rule naming one is
             * exactly the case §8.12.3's resolution exists for. The same reason
             * {@see \App\Auth\Providers\Bindings::forProject()} queries this
             * table directly.
             *
             * 🛑 And this reads a **type**, never grants anything. The
             * outcome can only be a refusal, so an id belonging to another
             * organisation cannot widen a rule — §12.3 matches at read time on
             * the ids `Bindings::forProject()` returns, which are scoped.
             */
            $type = DB::table('auth_provider_bindings')->where('id', $id)->value('type');

            if (! is_string($type)) {
                continue;
            }

            $classified = AccessLeaf::forDriver($type);

            if ($classified === null) {
                throw PolicyRefused::of(
                    RequirementRejection::UnknownDriver,
                    '§8.12.17 does not classify driver `'.$type.'`',
                );
            }

            if ($classified !== $pair['leaf']) {
                throw PolicyRefused::of(
                    RequirementRejection::Malformed,
                    '§8.12.17 classifies binding driver `'.$type.'` as `'.$classified->value
                    .'`, so it cannot be named as `'.$pair['leaf']->value.'`',
                );
            }
        }
    }

    /**
     * Bump the epochs and write the audit record — one place, every write.
     *
     * 🛑 §10.8 makes a policy write bump **both** `authz_epoch` and
     * `policy_generation`, and routing them all through here is what makes that
     * true of every write rather than of the writes somebody remembered.
     *
     * 🛑 And it re-asks §8.10.20 of every shared hostname the project is on
     * (RM-229): a policy is the commonest way to turn anonymous readers away,
     * so it is the commonest way to split one origin into two privacy levels.
     * Every caller runs this inside the transaction that made the write, so a
     * refusal takes the write back with it.
     *
     * @param  array<string, string>  $payload  §8.22.5: identifiers and fixed
     *                                          vocabulary only, never names or
     *                                          free text
     *
     * @throws DomainRefused
     */
    private function settle(Project $project, string $action, ?string $actorId, array $payload): void
    {
        Invalidation::bumpAuthz(
            projectId: (string) $project->id,
            cause: 'policy',
            policyWrite: true,
            organisationId: (string) $project->organisation_id,
            actorId: $actorId,
        );

        Audit::record(
            action: $action,
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: (string) $project->organisation_id,
            actorId: $actorId,
            subjectType: 'project',
            subjectId: (string) $project->id,
            payload: $payload,
        );

        SharedOrigin::recheck((string) $project->id);
    }

    /**
     * One query for the policy, one for its rules.
     *
     * @param  string  $projectId  raw 16 bytes
     * @return array{exists: bool, allow_network_only: bool, epoch: int, rules: list<array<string, mixed>>}
     */
    private function load(string $projectId): array
    {
        $policy = DB::table('reader_policies')
            ->where('project_id', $projectId)
            ->first(['id', 'allow_network_only_access', 'epoch']);

        if ($policy === null) {
            return ['exists' => false, 'allow_network_only' => false, 'epoch' => 0, 'rules' => []];
        }

        $rules = [];

        foreach (
            DB::table('reader_policy_rules')
                ->where('policy_id', $policy->id)
                ->orderBy('position')
                ->get([
                    'id', 'position', 'label', 'effect', 'requirement', 'version_selector',
                    'path_patterns', 'cache_mode', 'listed_override', 'shadow',
                    'not_before', 'not_after', 'grant_ttl_seconds',
                ]) as $row
        ) {
            $rules[] = [
                'id' => Uuid::toText((string) $row->id),
                'position' => (int) $row->position,
                'label' => (string) $row->label,
                'allow' => $row->effect === 'allow',
                'requirement' => (string) $row->requirement,
                'version_selector' => (string) $row->version_selector,
                'path_patterns' => (string) $row->path_patterns,
                'publicly_cacheable' => $row->cache_mode === 'public',
                'listed_override' => $row->listed_override === null ? null : (bool) $row->listed_override,
                'shadow' => (bool) $row->shadow,
                'not_before' => $row->not_before === null ? null : strtotime((string) $row->not_before),
                'not_after' => $row->not_after === null ? null : strtotime((string) $row->not_after),
                'grant_ttl_seconds' => $row->grant_ttl_seconds === null ? null : (int) $row->grant_ttl_seconds,
            ];
        }

        return [
            'exists' => true,
            'allow_network_only' => (bool) $policy->allow_network_only_access,
            'epoch' => (int) $policy->epoch,
            'rules' => $rules,
        ];
    }

    /**
     * Turn one cached row into a {@see PolicyRule}.
     *
     * 🛑 A row whose requirement this code cannot interpret keeps its place
     * and **denies** (RM-481). Dropping it was not fail-closed: §8.12.6 is
     * first-match-wins, so the next rule decided in its place, and a policy of
     * "`/internal` needs our sign-in, then everyone" served `/internal` to the
     * public once the sign-in's driver package was removed. Throwing would
     * turn one bad row into a 500 for every reader of the project. A deny with
     * the row's own selectors takes the same first-match slot and refuses,
     * whatever the row was; selectors that cannot be read either decode to
     * none, so the rule matches everything, the narrowest failure. The rule
     * is marked unreadable so the nightly linter names it
     * ({@see PolicyFinding::Unreadable}).
     *
     * @param  array<string, mixed>  $row
     */
    private function hydrate(array $row): PolicyRule
    {
        $requirement = json_decode(is_string($row['requirement'] ?? null) ? $row['requirement'] : '', true);

        $selector = json_decode(is_string($row['version_selector'] ?? null) ? $row['version_selector'] : '', true);
        $patterns = json_decode(is_string($row['path_patterns'] ?? null) ? $row['path_patterns'] : '', true);

        try {
            if (! is_array($requirement)) {
                throw PolicyRefused::of(RequirementRejection::Malformed, 'the stored requirement is not a JSON object');
            }

            /** @var array<string, mixed> $requirement */
            $parsed = Requirement::parse($requirement, allowNetworkOnly: true);
        } catch (PolicyRefused) {
            /*
             * 🛑 `allowNetworkOnly: true` here, and it is not a loosening. The
             * satisfiability invariant is a **write-time** rule (§8.12.7) and a
             * stored row has already passed it under the policy's own flag,
             * which may since have been turned off. Re-applying it at read time
             * would mean clearing the flag silently changed a rule's meaning —
             * the operator would have to re-save fifty rules to discover which.
             * The audited flag is what §8.12.7 makes the decision, and it was
             * made when the rule was written.
             */
            return new PolicyRule(
                id: is_string($row['id'] ?? null) ? $row['id'] : null,
                position: is_numeric($row['position'] ?? null) ? (int) $row['position'] : 0,
                label: is_string($row['label'] ?? null) ? $row['label'] : '',
                allow: false,
                // Never evaluated: §8.12.6 does not read a deny rule's requirement.
                requirement: Requirement::parse(['leaf' => 'public']),
                versionSlugs: self::strings(is_array($selector) ? ($selector['slugs'] ?? []) : []),
                languages: self::strings(is_array($selector) ? ($selector['languages'] ?? []) : []),
                pathPrefixes: self::strings($patterns),
                shadow: (bool) ($row['shadow'] ?? false),
                notBefore: is_numeric($row['not_before'] ?? null) ? (int) $row['not_before'] : null,
                notAfter: is_numeric($row['not_after'] ?? null) ? (int) $row['not_after'] : null,
                unreadable: true,
            );
        }

        return new PolicyRule(
            id: is_string($row['id'] ?? null) ? $row['id'] : null,
            position: is_numeric($row['position'] ?? null) ? (int) $row['position'] : 0,
            label: is_string($row['label'] ?? null) ? $row['label'] : '',
            allow: (bool) ($row['allow'] ?? false),
            requirement: $parsed,
            versionSlugs: self::strings(is_array($selector) ? ($selector['slugs'] ?? []) : []),
            languages: self::strings(is_array($selector) ? ($selector['languages'] ?? []) : []),
            pathPrefixes: self::strings($patterns),
            publicCacheMode: (bool) ($row['publicly_cacheable'] ?? false),
            listedOverride: is_bool($row['listed_override'] ?? null) ? $row['listed_override'] : null,
            shadow: (bool) ($row['shadow'] ?? false),
            notBefore: is_numeric($row['not_before'] ?? null) ? (int) $row['not_before'] : null,
            notAfter: is_numeric($row['not_after'] ?? null) ? (int) $row['not_after'] : null,
            grantTtlSeconds: is_numeric($row['grant_ttl_seconds'] ?? null) ? (int) $row['grant_ttl_seconds'] : null,
        );
    }

    /**
     * A list of strings from whatever JSON decoding produced.
     *
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $strings = [];

        foreach ($value as $item) {
            if (is_string($item)) {
                $strings[] = $item;
            }
        }

        return $strings;
    }

    /**
     * The policy rules that name a binding, as "project rule N", in any
     * project: a binding id is unique, so a match anywhere is this binding.
     *
     * 🛑 §8.12.19's "a referenced binding MUST NOT be deletable" (RM-487).
     * A rule names a binding inside its JSON requirement, where no foreign key
     * reaches, so {@see Bindings::delete()} asks here.
     *
     * @param  string  $bindingId  raw 16 bytes
     * @return list<string>
     */
    public function rulesNamingBinding(string $bindingId): array
    {
        $rows = DB::table('reader_policy_rules')
            ->join('reader_policies', 'reader_policies.id', '=', 'reader_policy_rules.policy_id')
            ->join('projects', 'projects.id', '=', 'reader_policies.project_id')
            ->where('reader_policy_rules.requirement', 'like', '%'.Uuid::toText($bindingId).'%')
            ->orderBy('projects.slug')
            ->orderBy('reader_policy_rules.position')
            ->get(['projects.slug', 'reader_policy_rules.position']);

        $named = [];

        foreach ($rows as $row) {
            $named[] = (is_string($row->slug) ? $row->slug : '?').' rule '.(is_numeric($row->position) ? (int) $row->position : 0);
        }

        return $named;
    }

    /**
     * The project's policy row, or null, for the API.
     *
     * 🛑 Here because this namespace is the one reader of the policy tables
     * (§17 Phase 21): a second reader would be a second reading of
     * first-match-wins.
     */
    public function policyRow(Project $project): ?\stdClass
    {
        return DB::table('reader_policies')->where('project_id', $project->id)->first();
    }

    /**
     * The project's rules in evaluation order, as stored.
     *
     * @return list<\stdClass>
     */
    public function ruleRows(Project $project): array
    {
        $policyId = DB::table('reader_policies')->where('project_id', $project->id)->value('id');

        if (! is_string($policyId)) {
            return [];
        }

        return array_values(DB::table('reader_policy_rules')
            ->where('policy_id', $policyId)
            ->orderBy('position')
            ->get()
            ->all());
    }

    /**
     * One rule by id, as stored.
     *
     * @param  string  $ruleId  raw 16 bytes
     */
    public function ruleRow(string $ruleId): ?\stdClass
    {
        return DB::table('reader_policy_rules')->where('id', $ruleId)->first();
    }

    /**
     * The project's policy generation (§10.8), which every policy write moves,
     * read afresh rather than from a model loaded before the write.
     */
    public function generationOf(Project $project): int
    {
        $generation = DB::table('projects')->where('id', $project->id)->value('policy_generation');

        return is_numeric($generation) ? (int) $generation : 0;
    }
}
