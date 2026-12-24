<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Redirects;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Project;
use App\Models\RedirectRule;
use App\Support\Invalidation;
use App\Support\Uuid;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The one place a redirect rule is written (§8.11.2, §8.11.3, §8.11.4).
 *
 * 🛑 Every refusal in §8.11 is a **save-time** refusal, and they are all
 * here. A rule that reached the table unvalidated would be a rule the
 * engine then has to be defensive about on every request — which is both
 * slower and, worse, a second place the policy lives. The engine is pure
 * and trusts its input precisely because nothing else can write one.
 */
final readonly class Redirects
{
    /**
     * §8.11.2 asks for "explicit ordering" and says nothing about how many.
     * 500 is the cap, chosen against the exit criterion's own figure: "a
     * 1,000-redirect project resolves in one query under 10 ms" is a
     * performance claim, not a licence, and the number that matters for
     * correctness is that a project cannot grow a rule set nobody can
     * reason about. A project needing more has a reorganisation problem
     * that a prefix rule would solve.
     */
    public const int MAX_RULES_PER_PROJECT = 500;

    /**
     * §8.8.10's redirect quota, "default 200", as `artifacts.quotas` sets it.
     *
     * 🛑 RM-45 (B-22): the setting was read by nothing, and every project got
     * the constant above. The constant is now the ceiling: a configured value
     * above it is held to it, for the reason the constant gives.
     */
    public static function ruleLimit(): int
    {
        $configured = config('artifacts.quotas.redirects_per_project');
        $limit = is_numeric($configured) ? (int) $configured : 200;

        return max(0, min($limit, self::MAX_RULES_PER_PROJECT));
    }

    /**
     * 🛑 §8.11.2's four status codes, and the pair that matters is 307/308:
     * they preserve the method and the body where 301/302 are permitted to
     * rewrite a POST into a GET. Read the Docs has only 301/302, which is why
     * a documentation API that moved cannot be expressed there.
     *
     * A constant rather than a literal inside {@see self::assertStatus()}
     * because §8.19.1's endpoint publishes the set a client may send, and the
     * published set and the enforced set must be the same declaration — two
     * reads of one fact drift apart.
     *
     * @var list<int>
     */
    public const array PERMITTED_STATUSES = [301, 302, 307, 308];

    /** @throws RedirectRefused */
    public function create(
        Project $project,
        RedirectKind $kind,
        string $from,
        string $to,
        int $status = 301,
        bool $forced = false,
        ?int $position = null,
        ?string $description = null,
        ?string $actorId = null,
    ): RedirectRule {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($project, $kind, $from, $to, $status, $forced, $position, $description, $actorId): RedirectRule {
            $this->assertStatus($status);

            $from = $this->normalisePattern($kind, $from);
            $to = $this->normaliseTarget($kind, $from, $to, (string) $project->organisation_id);

            $stored = $this->storedRules($project);

            $limit = self::ruleLimit();

            if (count($stored) >= $limit) {
                throw RedirectRefused::of(
                    RedirectRejection::TooManyRules,
                    $limit.' rules is the cap for one project (§8.8.10)',
                );
            }

            /*
             * 🛑 The cycle graph is built from LITERAL edges only, and the two
             * derived-target kinds have none.
             *
             * {@see self::normaliseTarget()} two methods down already says it:
             * for `clean_url` and `html_extension` the operator supplies a
             * **scope**, not a destination, and "validating it as a target would
             * refuse `/`, which is the commonest scope there is". The cycle detector
             * has to share that knowledge: without it, `/ → /` reads as a self-loop
             * and `redirect.cycle_detected` makes **both** of §8.11.2's URL-style
             * kinds impossible to create, at any scope — including the
             * `html_to_clean_url` §8.21.1's importer meets, one of the six types Read
             * the Docs offers and the one a theme switch produces.
             *
             * The termination argument for these two is runtime, not static, and
             * it is now a property of the engine rather than a hope: §8.11.3
             * fires each rule at most once per request, and §8.11.1's existence
             * probe stops a rewrite whose target is not published. A static
             * detector cannot model a rule whose target is computed from the
             * request, so it must not pretend to.
             */
            if (! $kind->derivesTarget()) {
                $cycle = CycleDetector::cycleFor($this->literalEdges($stored), ['from' => $from, 'to' => $to], $position);

                if ($cycle !== null) {
                    throw RedirectRefused::of(
                        RedirectRejection::CycleDetected,
                        implode(' → ', $cycle),
                    );
                }
            }

            $this->assertNoOppositeDerivation($kind, $from, $to, $stored);

            $rule = new RedirectRule;

            $rule->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $project->organisation_id,
                'project_id' => $project->id,
                'position' => $position ?? $this->nextPosition($project),
                'kind' => $kind,
                'forced' => $forced,
                'from_pattern' => $from,
                'to_target' => $to,
                'status' => $status,
                'enabled' => true,
                'description' => $description,
            ]);

            try {
                $rule->save();
            } catch (UniqueConstraintViolationException) {
                /*
                 * 🛑 Caught from the database rather than checked first, because
                 * a check-then-insert loses the race that matters: two rules
                 * created at once would both see the position free. The unique
                 * index is the arbiter and this turns its error into §8.1.11's
                 * own identifier.
                 */
                throw RedirectRefused::of(
                    RedirectRejection::PositionRefused,
                    'position '.$rule->position.' is taken',
                );
            }

            $this->settle($project, 'redirect.rule_created', $rule, $actorId);

            return $rule;
        });
    }

    /**
     * Turn a rule off, or back on.
     *
     * 🛑 Not a delete. §8.11's whole subject is URLs that survive, and the
     * common operator action is "disable this and see what breaks" — a
     * delete frees the position and loses the rule, so the undo is a
     * retype.
     */
    public function setEnabled(RedirectRule $rule, bool $enabled, ?string $actorId = null): RedirectRule
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($rule, $enabled, $actorId): RedirectRule {
            if ($rule->enabled === $enabled) {
                return $rule;
            }

            $rule->forceFill(['enabled' => $enabled])->save();

            $project = Project::query()->find($rule->project_id);

            if ($project instanceof Project) {
                $this->settle($project, $enabled ? 'redirect.rule_enabled' : 'redirect.rule_disabled', $rule, $actorId);
            }

            return $rule;
        });
    }

    /** Delete a rule, then bump the project's epoch and record the change. */
    public function delete(RedirectRule $rule, ?string $actorId = null): void
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        DB::transaction(function () use ($rule, $actorId): void {
            $project = Project::query()->find($rule->project_id);

            $rule->delete();

            if ($project instanceof Project) {
                $this->settle($project, 'redirect.rule_deleted', $rule, $actorId);
            }
        });
    }

    /**
     * Every enabled rule for a project, in position order, from **one**
     * query, cached on the routing epoch.
     *
     * 🛑 §17's exit criterion in one method: "a 1,000-redirect project
     * resolves in one query under 10 ms". The query is here and nowhere
     * else, and the cache key carries the epoch so a rule change is picked
     * up by addressing a different key rather than by a purge (§8.9.10).
     */
    public function setFor(string $projectId, int $routingEpoch): RedirectSet
    {
        $cached = Cache::remember(
            'redirects:2:'.Uuid::toText($projectId).':'.$routingEpoch,
            300,
            function () use ($projectId): array {
                $rules = [];

                /*
                 * 🛑 `DB::table`, not the model, and for two reasons that
                 * point the same way.
                 *
                 * **Tenancy.** `RedirectRule` is organisation-scoped, and
                 * this runs on the serving path where no organisation is
                 * current and none can be — a request is a hostname and a
                 * path. The scope would raise "No organisation context
                 * declared (§8.2.1)", which is exactly the trap
                 * `PermittedHosts` meets on the handshake path. The project id
                 * is already the boundary here: it came out of the routing
                 * snapshot, which resolved it from the host.
                 *
                 * **Cost.** §17's criterion is "a 1,000-redirect project
                 * resolves in one query under 10 ms", and hydrating a
                 * thousand Eloquent models with casts and events spends most
                 * of that budget on objects this closure throws away.
                 */
                foreach (
                    DB::table('redirect_rules')
                        ->where('project_id', $projectId)
                        ->where('enabled', true)
                        ->orderBy('position')
                        ->get(['id', 'position', 'kind', 'forced', 'from_pattern', 'to_target', 'status']) as $rule
                ) {
                    $rules[] = [
                        'id' => Uuid::toText((string) $rule->id),
                        'position' => (int) $rule->position,
                        'kind' => (string) $rule->kind,
                        'forced' => (bool) $rule->forced,
                        'from' => self::asRequested((string) $rule->kind, (string) $rule->from_pattern),
                        'to' => self::escaped((string) $rule->to_target),
                        'status' => (int) $rule->status,
                    ];
                }

                return $rules;
            },
        );

        /** @var list<array{id: string, position: int, kind: string, forced: bool, from: string, to: string, status: int}> $cached */
        return new RedirectSet($cached, RegexGuard::enabled());
    }

    /**
     * A pattern in the spelling a request arrives in.
     *
     * An operator writes `/café/`, and a browser asks for `/caf%C3%A9/`, so the
     * rule matched nothing (RM-435). What is already escaped is left alone, and
     * so is a regular expression, which is written against the address itself.
     */
    private static function asRequested(string $kind, string $from): string
    {
        return $kind === RedirectKind::Regex->value ? $from : self::escaped($from);
    }

    /** A space or a non-ASCII character as `%XX`, which is all a `Location` may carry; the rest as written. */
    private static function escaped(string $address): string
    {
        return (string) preg_replace_callback('/[^\x21-\x7E]/', static fn (array $byte): string => rawurlencode($byte[0]), $address);
    }

    /** @throws RedirectRefused */
    private function assertStatus(int $status): void
    {
        if (! in_array($status, self::PERMITTED_STATUSES, true)) {
            throw RedirectRefused::of(
                RedirectRejection::StatusRefused,
                $status.' is not 301, 302, 307 or 308',
            );
        }
    }

    /** @throws RedirectRefused */
    private function normalisePattern(RedirectKind $kind, string $from): string
    {
        $from = trim($from);

        if ($from === '') {
            throw RedirectRefused::of(RedirectRejection::PatternMalformed, 'empty');
        }

        if ($kind === RedirectKind::Regex) {
            /*
             * 🛑 §8.11.4's kill switch, checked here rather than in the
             * guard: it is policy, not containment, and keeping it out of
             * `RegexGuard` is what lets that class stay pure. An
             * installation that has turned regex rules off refuses to
             * **create** one; the ones it already has are skipped by the
             * engine rather than deleted, so turning the switch back on
             * restores them.
             */
            if (! RegexGuard::enabled()) {
                throw RedirectRefused::of(
                    RedirectRejection::RegexDisabled,
                    'regular-expression rules are disabled for this installation (§8.11.4)',
                );
            }

            RegexGuard::assertUsable($from);

            return $from;
        }

        if (! str_starts_with($from, '/')) {
            throw RedirectRefused::of(
                RedirectRejection::PatternMalformed,
                '"'.$from.'" is not root-relative; a pattern that is not anchored at the root matches nothing',
            );
        }

        if (str_contains($from, ':splat') && ! $kind->carriesSplat()) {
            throw RedirectRefused::of(
                RedirectRejection::SplatNotAvailable,
                $kind->value.' rules have no remainder to put in :splat',
            );
        }

        /*
         * 🛑 Trailing only, and refused rather than tolerated.
         *
         * Both matchers strip a `:splat` off the **end** of the pattern and
         * treat what is left as a literal prefix. A pattern with the splat in
         * the middle is therefore stored happily and then matches nothing at
         * all — a redirect an operator can see in the dashboard and cannot
         * get to fire, with no error anywhere to explain it. Read the Docs
         * takes the same position for the same reason: "Prefix and infix
         * wildcards are not supported."
         */
        if (str_contains($from, ':splat') && ! str_ends_with($from, ':splat')) {
            throw RedirectRefused::of(
                RedirectRejection::PatternMalformed,
                ':splat must be the end of the pattern; "'.$from.'" would match nothing',
            );
        }

        return $from;
    }

    /** @throws RedirectRefused */
    private function normaliseTarget(RedirectKind $kind, string $from, string $to, string $organisationId): string
    {
        /*
         * 🛑 The two URL-style kinds derive their target from the request,
         * so what the operator supplies is a **scope** and not a
         * destination. Validating it as a target would refuse `/`, which is
         * the commonest scope there is.
         */
        if ($kind->derivesTarget()) {
            /*
             * 🛑 The pattern is the scope, and it is what is stored. The
             * engine scopes these two kinds by their pattern, so whatever was
             * sent as `to` was never read, and the conflict check below read
             * it instead (RM-797, B08-8).
             */
            if (! str_starts_with($from, '/')) {
                throw RedirectRefused::of(RedirectRejection::TargetMalformed, 'a scope must be root-relative');
            }

            return $from;
        }

        /*
         * 🛑 A `prefix` pattern must end in `:splat`. Without it the engine
         * reads the pattern as a bare prefix and sends every page under it to
         * one page, the accident the check below exists to refuse, and it was
         * refused only when the splat was written in the pattern, so leaving
         * it out of both got through (RM-797, B08-9).
         */
        if ($kind === RedirectKind::Prefix && ! str_ends_with($from, ':splat')) {
            throw RedirectRefused::of(
                RedirectRejection::SplatMissing,
                'a prefix rule\'s pattern ends in :splat, as "'.rtrim($from, '/').'/:splat"; '.
                'without it every page under "'.$from.'" would land on "'.$to.'"',
            );
        }

        if ($kind->carriesSplat() && str_contains($from, ':splat') && ! str_contains($to, ':splat')) {
            /*
             * 🛑 A prefix rule whose target drops the splat sends every
             * page in a section to one page. That is occasionally what
             * somebody means and overwhelmingly what they did by accident,
             * so it is refused and the deliberate case is written as an
             * `exact` rule on the section root plus a prefix rule, or as a
             * target that mentions `:splat` and ignores it.
             */
            throw RedirectRefused::of(
                RedirectRejection::SplatMissing,
                'the pattern captures a remainder and the target discards it: '.
                'every page under "'.$from.'" would land on "'.$to.'"',
            );
        }

        $to = $kind === RedirectKind::Regex || str_contains($to, ':splat')
            ? $this->normaliseTemplate($to)
            : RedirectTarget::normalise($to, $organisationId);

        if ($kind !== RedirectKind::Regex && $to === $from) {
            throw RedirectRefused::of(RedirectRejection::SelfRedirect, $from.' redirects to itself');
        }

        return $to;
    }

    /**
     * A target carrying `:splat` or `$1` cannot be parsed as a URL, so it
     * is checked for the things that would make the **expanded** target
     * dangerous and left otherwise alone.
     *
     * 🛑 The expansion happens at request time from a path that has already
     * passed §8.9.6's canonical-path check, so the substituted text cannot
     * contain a control byte, a backslash or a dot segment. What it could
     * contain is the start of an absolute URL, which is why a template may
     * not begin with a scheme or with `//`.
     *
     * @throws RedirectRefused
     */
    private function normaliseTemplate(string $to): string
    {
        $to = trim($to);

        if ($to === '' || strlen($to) > RedirectTarget::MAX_BYTES) {
            throw RedirectRefused::of(RedirectRejection::TargetMalformed, 'empty or over the cap');
        }

        if (preg_match('/[\x00-\x20\x7f]/', $to) === 1) {
            throw RedirectRefused::of(RedirectRejection::TargetMalformed, 'control byte or whitespace');
        }

        if (str_starts_with($to, '//') || str_starts_with($to, '/\\')) {
            throw RedirectRefused::of(RedirectRejection::TargetMalformed, 'scheme-relative');
        }

        if (! str_starts_with($to, '/')) {
            throw RedirectRefused::of(
                RedirectRejection::TargetMalformed,
                'a template target must be root-relative; an absolute one cannot be checked against a proven host until it is expanded, and by then it is a Location header',
            );
        }

        return $to;
    }

    /**
     * Every stored rule's kind and pair, read once per create.
     *
     * The kind comes back because two of the three things `create()` asks of
     * the existing set depend on it: the cycle graph excludes the kinds whose
     * target is derived, and the opposite-derivation check looks only at
     * those. A query per question would be three reads of one fact.
     *
     * @return list<array{kind: RedirectKind, from: string, to: string, position: int}>
     */
    private function storedRules(Project $project): array
    {
        $rules = [];

        foreach (
            RedirectRule::query()
                ->where('project_id', $project->id)
                ->orderBy('position')
                ->get(['kind', 'from_pattern', 'to_target', 'position']) as $rule
        ) {
            $rules[] = [
                'kind' => $rule->kind,
                'from' => (string) $rule->from_pattern,
                'to' => (string) $rule->to_target,
                'position' => (int) $rule->position,
            ];
        }

        return $rules;
    }

    /**
     * The subset of stored rules that have a literal destination.
     *
     * @param  list<array{kind: RedirectKind, from: string, to: string, position: int}>  $stored
     * @return list<array{from: string, to: string, position: int}>
     */
    private function literalEdges(array $stored): array
    {
        $edges = [];

        foreach ($stored as $rule) {
            if ($rule['kind']->derivesTarget()) {
                continue;
            }

            $edges[] = ['from' => $rule['from'], 'to' => $rule['to'], 'position' => $rule['position']];
        }

        return $edges;
    }

    /**
     * 🛑 One scope cannot be both `clean_url` and `html_extension`.
     *
     * The pair is a contradiction, not a loop: `clean_url` rewrites
     * `/page.html` to `/page/` and `html_extension` rewrites it straight
     * back. §8.11.3's fire-once rule means the request terminates rather
     * than spinning, so the symptom is not an outage — it is that half the
     * project's URLs end up at whichever rule has the lower position, and
     * the operator reads their own configuration as if both applied.
     * Refused here because the cycle detector above structurally cannot see
     * it: neither rule has a literal edge to put in the graph.
     *
     * @param  list<array{kind: RedirectKind, from: string, to: string, position: int}>  $stored
     *
     * @throws RedirectRefused
     */
    private function assertNoOppositeDerivation(
        RedirectKind $kind,
        string $from,
        string $to,
        array $stored,
    ): void {
        if (! $kind->derivesTarget()) {
            return;
        }

        $opposite = $kind === RedirectKind::CleanUrl ? RedirectKind::HtmlExtension : RedirectKind::CleanUrl;

        foreach ($stored as $rule) {
            if ($rule['kind'] !== $opposite) {
                continue;
            }

            // The patterns, which the engine scopes by, not the stored targets (RM-797, B08-8).
            if ($this->scopesOverlap($rule['from'], $from)) {
                throw RedirectRefused::of(
                    RedirectRejection::CycleDetected,
                    $opposite->value.' already covers "'.$rule['from'].'", which '.$kind->value
                        .' would undo for "'.$from.'"',
                );
            }
        }
    }

    /** Whether either scope contains the other, on a segment boundary. */
    private function scopesOverlap(string $a, string $b): bool
    {
        $a = rtrim($a, '/').'/';
        $b = rtrim($b, '/').'/';

        return str_starts_with($a, $b) || str_starts_with($b, $a);
    }

    private function nextPosition(Project $project): int
    {
        $highest = DB::table('redirect_rules')
            ->where('project_id', $project->id)
            ->max('position');

        return is_numeric($highest) ? ((int) $highest) + 1 : 1;
    }

    /**
     * Bump the epoch and record the change.
     *
     * 🛑 Through §10.8's one registry, never by incrementing the column
     * here: an architecture test asserts that `Invalidation` is the only
     * thing that moves an epoch, and the epoch is how `setFor()`'s cache
     * key changes.
     */
    private function settle(Project $project, string $action, RedirectRule $rule, ?string $actorId): void
    {
        Invalidation::bumpRouting(
            (string) $project->id,
            'redirect',
            (string) $project->organisation_id,
        );

        // RM-529 (§8.22.4): the person or token that made the change, never "the system".
        Audit::record(
            action: $action,
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: (string) $project->organisation_id,
            actorId: $actorId,
            subjectType: 'redirect_rule',
            subjectId: (string) $rule->id,
            payload: ['kind' => $rule->kind->value, 'position' => $rule->position],
        );
    }
}
