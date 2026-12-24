<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\Scope;
use App\Readers\Grants\Grant;
use App\Readers\ReaderSessions;
use App\Seo\Jobs\RegenerateGeneratedFiles;
use App\Seo\RegenerateAfterAuthorisation;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 The one place an epoch is bumped (§10.8).
 *
 * §10.8: "One registry, because ten uncoordinated counters produce an
 * irreproducible stale-authorisation bug." A registry that only *described* the
 * epochs would leave the counters uncoordinated anyway, so the bumping lives
 * here too — and an architecture test asserts that nothing else increments one.
 *
 * Each bump is a single atomic SQL increment, never a read-modify-write. Two
 * concurrent domain changes must both be reflected: with `routing_epoch = ? + 1`
 * computed in PHP, the second write would overwrite the first and the cache key
 * would stay where one of them left it. `routing_epoch + 1` in SQL cannot lose
 * a bump.
 */
final class Invalidation
{
    /**
     * Every epoch and generation a cache key or a grant carries, by table.
     *
     * @var array<string, list<string>>
     */
    private const array RESTORED_COUNTERS = [
        'projects' => ['routing_epoch', 'authz_epoch', 'identity_epoch', 'permission_epoch', 'policy_generation'],
        'users' => ['permission_epoch'],
        'project_versions' => ['serving_epoch'],
    ];

    /** How far past the old timeline a restored counter is moved, when nothing older can be read. */
    public const int RESTORE_STEP = 1000;

    /**
     * The highest value each counter holds now, read before a restore drops
     * the tables (§15.2).
     *
     * @return array<string, array<string, int>> table => column => highest
     */
    public static function restoreFloors(): array
    {
        $floors = [];

        foreach (self::RESTORED_COUNTERS as $table => $columns) {
            foreach ($columns as $column) {
                $highest = DB::getSchemaBuilder()->hasColumn($table, $column)
                    ? DB::table($table)->max($column)
                    : null;
                $floors[$table][$column] = is_numeric($highest) ? (int) $highest : 0;
            }
        }

        return $floors;
    }

    /**
     * 🛑 Move every restored counter past the timeline it replaced (§15.2,
     * §10.8, §8.12.15).
     *
     * A restore wrote back the epochs the backup held, lower than the live
     * ones. A reader grant minted before it carried the higher epoch, and the
     * verifier refuses only one below the current, so a reader revoked after
     * the restore kept reading until the grant expired; and once a restored
     * counter climbed back to a value used before, a policy cached under it
     * answered from the abandoned timeline (RM-804, B32-0). Each counter is
     * set above both its restored value and the highest it held before, by
     * {@see self::RESTORE_STEP}, so no key or grant from before is reachable.
     *
     * @param  array<string, array<string, int>>  $floors  from {@see self::restoreFloors()}
     */
    public static function advancePastRestore(array $floors): void
    {
        foreach (self::RESTORED_COUNTERS as $table => $columns) {
            if (! DB::getSchemaBuilder()->hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! DB::getSchemaBuilder()->hasColumn($table, $column)) {
                    continue;
                }

                // Past its own restored value, then past the old timeline's highest.
                $floor = ($floors[$table][$column] ?? 0) + self::RESTORE_STEP;
                DB::table($table)->increment($column, self::RESTORE_STEP);
                DB::table($table)->where($column, '<', $floor)->update([$column => $floor]);
            }
        }
    }

    /**
     * Bump a project's `routing_epoch` (§8.9.10).
     *
     * 🛑 Per **project**, which §8.9.10 is explicit about: the epoch is "the
     * **project's** `routing_epoch` … so that one project's domain change cannot
     * invalidate every other project's resolution cache". A single
     * installation-wide counter would make every domain edit a full cache flush,
     * and on a busy installation that is a thundering herd on the hottest path.
     *
     * Staleness is 0 because the epoch is *in* the resolution cache key — a
     * bump addresses different keys, so there is no window in which a stale
     * entry can be read. Nothing is purged and nothing needs to be.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string  $cause  one of §10.8's four: domain, mount, redirect,
     *                         version pointer change
     * @param  string|null  $organisationId  raw 16 bytes, for the audit record
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     */
    public static function bumpRouting(
        string $projectId,
        string $cause,
        ?string $organisationId = null,
        ?string $actorId = null,
        bool $regenerate = true,
    ): void {
        /*
         * 🛑 §8.11.6's files follow what routing serves (RM-562). Hiding,
         * deactivating, renaming or deleting a version, and mounting or
         * unmounting a domain, moved this epoch and nothing else, so
         * sitemap.xml and llms.txt kept listing a hidden version and a new
         * canonical domain kept the old one's `Disallow: /` until somebody
         * published. After the commit, as an authorisation change is; a
         * publish regenerates itself and passes `false`.
         */
        if ($regenerate) {
            RegenerateAfterAuthorisation::schedule($projectId);
        }

        $affected = DB::table('projects')
            ->where('id', $projectId)
            // Atomic. See the class note: a value computed in PHP loses a
            // concurrent bump, and losing a bump means serving stale routing.
            ->update(['routing_epoch' => DB::raw('`routing_epoch` + 1')]);

        if ($affected === 0 || $organisationId === null) {
            /*
             * A soft-deleted or absent project needs no bump, and without an
             * organisation there is no chain to append to. Not an error:
             * §8.22.6's recovery window means a deleted project's rows are
             * still there, and bumping an epoch nothing reads is harmless.
             */
            return;
        }

        Audit::record(
            action: 'epoch.bumped',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $organisationId,
            actorId: $actorId,
            subjectType: 'project',
            subjectId: $projectId,
            // §8.22.5: identifiers and fixed vocabulary only. `cause` is one of
            // §10.8's four named triggers, not free text.
            payload: ['epoch' => Epoch::Routing->value, 'cause' => $cause],
        );
    }

    /**
     * 🛑 Bump a project's `authz_epoch` and, for a policy write, its
     * `policy_generation` (§10.8, §8.12).
     *
     * §10.8: `authz_epoch` is bumped by "policy, rule, binding, visibility
     * change" and keys "decision caches, grant `ep`". §8.12.13 is the reason it
     * has to be a bump rather than a purge: "revoking a session or editing a
     * policy takes effect on the **next request**, because the decision is made
     * in the application against the current epoch". A cache keyed on the epoch
     * is addressed differently the moment it moves, so there is no window in
     * which a stale decision can be read — the same structural zero
     * `routing_epoch` gets, for the same reason.
     *
     * 🛑 **Two counters, one statement.** A policy write moves both, and it
     * moves them in a single `UPDATE` so there is no instant at which the
     * decision caches have been invalidated and search has not. §8.12.21 makes
     * search fail closed while `search_generation` lags `policy_generation`, so
     * the order of two separate statements would decide whether a project's
     * search is briefly disabled or briefly wrong — and one of those is a
     * disclosure.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string  $cause  one of §10.8's four: policy, rule, binding,
     *                         visibility change
     * @param  bool  $policyWrite  true when a policy or rule row changed, which
     *                             §10.8 makes the trigger for
     *                             `policy_generation`
     * @param  string|null  $organisationId  raw 16 bytes, for the audit record
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     */
    public static function bumpAuthz(
        string $projectId,
        string $cause,
        bool $policyWrite = false,
        ?string $organisationId = null,
        ?string $actorId = null,
    ): void {
        $columns = ['authz_epoch' => DB::raw('`authz_epoch` + 1')];

        if ($policyWrite) {
            $columns['policy_generation'] = DB::raw('`policy_generation` + 1');
        }

        $affected = DB::table('projects')->where('id', $projectId)->update($columns);

        if ($affected > 0) {
            /*
             * 🛑 §8.12.21, RM-243: the generated files are built from the
             * authorised view, and this is the one place every change to it
             * passes. Rebuilt after the commit; until then the serving path
             * refuses the copy stamped with the old epoch.
             */
            RegenerateAfterAuthorisation::schedule($projectId);
        }

        if ($affected === 0 || $organisationId === null) {
            // Same reasoning as bumpRouting(): a deleted project needs no bump,
            // and without an organisation there is no chain to append to.
            return;
        }

        $epochs = [Epoch::Authz->value];

        if ($policyWrite) {
            $epochs[] = Epoch::PolicyGeneration->value;
        }

        Audit::record(
            action: 'epoch.bumped',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $organisationId,
            actorId: $actorId,
            subjectType: 'project',
            subjectId: $projectId,
            // §8.22.5: identifiers and fixed vocabulary only.
            payload: ['epoch' => implode(',', $epochs), 'cause' => $cause],
        );
    }

    /**
     * The same, for every project something reaches: one, an organisation's, or
     * all of them (§10.8, RM-430). A sign-in binding is set at any of the three.
     *
     * One statement for the epochs and one audit event for the change. The
     * crawler files are rebuilt by a queued job where there may be many projects,
     * because the request that changed the binding should not wait for them.
     *
     * @param  string|null  $scopeId  raw 16 bytes; null for the installation
     * @param  string  $cause  what changed, for the audit row; never free text from a user
     * @param  string|null  $organisationId  raw 16 bytes; null for the installation
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     */
    public static function bumpAuthzWithin(Scope $reach, ?string $scopeId, string $cause, ?string $organisationId = null, ?string $actorId = null): void
    {
        if ($reach === Scope::Project) {
            self::bumpAuthz((string) $scopeId, $cause, organisationId: $organisationId, actorId: $actorId);

            return;
        }

        $affected = DB::table('projects')
            ->when($reach !== Scope::Installation, static fn (Builder $query): Builder => $query->where('organisation_id', $organisationId ?? $scopeId))
            ->update(['authz_epoch' => DB::raw('`authz_epoch` + 1')]);

        if ($affected === 0) {
            return;
        }

        DB::afterCommit(static fn (): mixed => dispatch(new RegenerateGeneratedFiles($reach === Scope::Installation ? null : ($organisationId ?? $scopeId))));

        Audit::record(
            action: 'epoch.bumped',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $reach === Scope::Installation ? null : ($organisationId ?? $scopeId),
            actorId: $actorId,
            // An event names no subject where there is no one project (§8.22.2), as bumpPermission() does.
            payload: ['epoch' => Epoch::Authz->value, 'cause' => $cause, 'reach' => $reach->value],
        );
    }

    /**
     * 🛑 Bump a project's `identity_epoch` (§10.8).
     *
     * §10.8: bumped by "reader deprovision, group change, session revoke",
     * keying "grant `ep`" with a staleness bound of "1 request at Tier A/B".
     *
     * 🛑 **Separate from `authz_epoch`, and the separation is the point.** Both
     * feed §8.12.11's combined epoch, so either one moving invalidates every
     * outstanding grant — which means a single counter would work just as well
     * for invalidation and would destroy the registry's evidence. §10.8 asks
     * each epoch to declare "what bumps it"; an operator reading an audit event
     * that says `identity_epoch` knows a reader's standing changed, and one
     * that says `authz_epoch` knows the policy did. Folded together, every bump
     * would say "something".
     *
     * 🛑 Not bumped by a dashboard **role** change. §10.8 gives that to
     * `permission_epoch` ({@see self::bumpPermission()}), which is the third
     * term of the same combined epoch. Widening this epoch's trigger list to
     * cover it would close the same window and make the registry's own
     * declaration false, so the right counter closes it instead and
     * {@see ReaderSessions} re-derives the role on the next request.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string  $cause  one of §10.8's three: reader deprovision, group
     *                         change, session revoke
     * @param  string|null  $organisationId  raw 16 bytes, for the audit record
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     */
    public static function bumpIdentity(
        string $projectId,
        string $cause,
        ?string $organisationId = null,
        ?string $actorId = null,
    ): void {
        $affected = DB::table('projects')
            ->where('id', $projectId)
            ->update(['identity_epoch' => DB::raw('`identity_epoch` + 1')]);

        if ($affected === 0 || $organisationId === null) {
            // Same reasoning as bumpRouting(): a deleted project needs no bump,
            // and without an organisation there is no chain to append to.
            return;
        }

        Audit::record(
            action: 'epoch.bumped',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $organisationId,
            actorId: $actorId,
            subjectType: 'project',
            subjectId: $projectId,
            // §8.22.5: identifiers and fixed vocabulary only.
            payload: ['epoch' => Epoch::Identity->value, 'cause' => $cause],
        );
    }

    /**
     * 🛑 Bump `permission_epoch` for the people and the projects one privilege
     * change reaches (§10.8, §8.13.3, §8.12.11).
     *
     * **One epoch, two counters, one call.** The change has two audiences and
     * each reads its own counter:
     *
     * - `users.permission_epoch` keys the **dashboard session**. §8.13.3 wants
     *   "identifier regenerated … on privilege change, with a permission epoch
     *   compared on every request", and the comparison is the
     *   `RegenerateSessionOnPrivilegeChange` middleware's, against the stamp
     *   the session carries. Named rather than linked: a link needs an import,
     *   and the `laravel` preset keeps `App\Http` to `App\Http` and
     *   `App\Providers`.
     * - `projects.permission_epoch` keys the **reader grant**. §12.3 puts a
     *   reader at `members` because of a role, and the grant carries that level
     *   so that Tier A needs no database read. A per-user counter cannot reach
     *   a check that reads nothing, so the change moves the counter of every
     *   project it reaches. That counter is the third term of
     *   {@see Grant::combinedEpoch()}, so the next request refuses the grant,
     *   re-reads the session and re-derives the role.
     *
     * Both increments are atomic SQL, for the reason the class note gives.
     *
     * 🛑 The reach is the scope of the assignment, and it errs wide:
     *
     * - `project`: that project;
     * - `organisation`: every project of the organisation, including any that
     *   opted out of inheritance. Bumping a project the change does not affect
     *   costs its readers one session read each, and missing one it does affect
     *   would be a disclosure;
     * - `collection`: every project of the organisation. §12.1 resolves no
     *   collection role onto a project today, so this changes no reader's level,
     *   and when one does resolve, the bump is already wide enough;
     * - `installation`: every project. An installation role reaches all of
     *   them;
     * - `null`: no project. The change cannot alter a reader's level, as with
     *   team membership, which §8.7.8 reads and §12.3 does not.
     *
     * @param  string  $cause  one of §10.8's: role assignment change, role
     *                         inheritance change, team membership change
     * @param  list<string>  $userIds  raw 16 bytes each: the people whose
     *                                 dashboard sessions the change reaches
     * @param  Scope|null  $reach  the scope the change applies at; null when no
     *                             reader's level can depend on it
     * @param  string|null  $scopeId  raw 16 bytes: the project, for a
     *                                `project` reach
     * @param  string|null  $organisationId  raw 16 bytes: the organisation, for
     *                                       an `organisation` or `collection`
     *                                       reach, and the audit chain. Null
     *                                       records on the installation chain
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws \InvalidArgumentException when the reach names no row to bump.
     *                                   Thrown inside the caller's transaction,
     *                                   so the privilege change is rolled back
     *                                   with it rather than left without a bump
     */
    public static function bumpPermission(
        string $cause,
        array $userIds,
        ?Scope $reach = null,
        ?string $scopeId = null,
        ?string $organisationId = null,
        ?string $actorId = null,
    ): void {
        $increment = ['permission_epoch' => DB::raw('`permission_epoch` + 1')];
        $people = array_values(array_unique($userIds));
        $affected = 0;

        if ($people !== []) {
            $affected += DB::table('users')
                ->whereIn('id', $people)
                ->update($increment);
        }

        $projects = match ($reach) {
            null => null,
            Scope::Installation => DB::table('projects'),
            Scope::Organisation, Scope::Collection => DB::table('projects')->where(
                'organisation_id',
                $organisationId ?? throw new \InvalidArgumentException('An organisation-wide permission bump needs the organisation.'),
            ),
            Scope::Project => DB::table('projects')->where(
                'id',
                $scopeId ?? throw new \InvalidArgumentException('A project permission bump needs the project.'),
            ),
        };

        if ($projects !== null) {
            $affected += $projects->update($increment);
        }

        if ($affected === 0) {
            // Nothing reads a counter nobody holds. Same reasoning as
            // bumpRouting(): an absent row needs no bump and no record.
            return;
        }

        Audit::record(
            action: 'epoch.bumped',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $reach === Scope::Installation ? null : $organisationId,
            actorId: $actorId,
            subjectType: $reach === Scope::Project ? 'project' : null,
            subjectId: $reach === Scope::Project ? $scopeId : null,
            // §8.22.5: identifiers and fixed vocabulary only. The people are
            // counted, not named: the change that caused the bump is audited
            // by its own writer, with the subject it concerns.
            payload: [
                'epoch' => Epoch::Permission->value,
                'cause' => $cause,
                'reach' => $reach === null ? 'dashboard' : $reach->value,
                'users' => count($people),
            ],
        );
    }

    /**
     * The increment expression for `serving_epoch` (§8.8.4, §10.8).
     *
     * 🛑 An **expression**, not an update, and that is the point. §8.8.4 makes
     * publication "a **single** compare-and-swap row update", so the epoch has
     * to move *inside* that one statement rather than in a second one beside
     * it. Returning the expression lets the Publisher fold it into its CAS while
     * this class stays the only place that knows how an epoch advances — which
     * is what §10.8's "one registry" is for.
     *
     * The first version performed its own UPDATE. Functionally fine, inside the
     * same transaction and the same row lock, but it made §8.8.4's "single row
     * update" two statements — and the test asserting that criterion caught it.
     * Folded in, §10.8's "0 (CAS)" staleness is literal rather than argued: the
     * pointer and the epoch are the same write.
     *
     * Not audited separately. The flip it rides on is already audited as
     * `version.published` or `version.rolled_back`, and a second record of one
     * event would double every publish in the chain for no extra fact.
     */
    public static function servingEpochIncrement(): Expression
    {
        return DB::raw('`serving_epoch` + 1');
    }

    /**
     * 🛑 Advance a project's `search_generation` — §10.8's "reindex" bump, and
     * §8.16.7's atomic swap.
     *
     * One `UPDATE`, which is the whole of §8.16.7's "Republishing MUST bump the
     * generation with **no window in which both generations answer**". A query
     * reads this column once and matches only the scope rows carrying its value,
     * so it sees either the old generation or the new one, never a mixture —
     * and the new one was complete before this statement ran. Two statements
     * here, or a read-modify-write, would reintroduce the window the
     * requirement names.
     *
     * 🛑 `$policyGeneration` is passed in, and it must be the value the indexer
     * observed **before** it started reading. §8.12.21 disables search while the
     * index lags the policy; the index reflects the policy as it was when the
     * pass began, so a policy write during the pass must leave the gate closed.
     * Reading `policy_generation` here — the obvious `DB::raw` — would adopt the
     * newer value and claim the index honoured a policy it never saw, which is
     * the disclosing direction of §10.8's "fail closed".
     *
     * Not audited. §8.22's trail is for things people and systems *decide*; a
     * reindex decides nothing, and `search_indexed_at` plus
     * `search_build_index` are the record an operator actually needs. The
     * other bumps here are audited because each one is somebody changing a
     * policy, a domain or a session.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  int  $generation  the completed generation, which becomes live
     * @param  int  $policyGeneration  observed before the pass began
     * @param  int  $sections  §8.16.1's threshold input
     */
    public static function advanceSearchGeneration(
        string $projectId,
        int $generation,
        int $policyGeneration,
        int $sections,
    ): void {
        DB::table('projects')->where('id', $projectId)->update([
            'search_generation' => $generation,
            'search_policy_generation' => $policyGeneration,
            'search_indexed_at' => now(),
            'search_section_count' => $sections,
            'updated_at' => now(),
        ]);
    }
}
