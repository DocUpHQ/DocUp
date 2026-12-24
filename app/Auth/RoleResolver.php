<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Resolves dashboard capabilities by **additive union** over the scope chain
 * (§12.1, §8.13.1).
 *
 * 🛑 Union, not nearest-wins. A person holding `org_member` on an organisation
 * and `project_admin` on one of its projects has the capabilities of both. §12.1
 * is explicit that one request legitimately spans four scopes, and that this is
 * why `spatie/laravel-permission` is rejected: it cannot express the union, and
 * its teams mode carries a single ambient team id with a documented ordering
 * gotcha in queued jobs.
 *
 * Queried through the query builder rather than Eloquent, deliberately.
 * `role_assignments` holds installation-scope rows with a NULL
 * `organisation_id`, and the §8.2.1 global tenancy scope would filter exactly
 * those away — so an installation owner would silently lose every capability
 * the moment a tenant context was declared. Authorisation must see the whole
 * table.
 */
final class RoleResolver
{
    /**
     * Roles read for a list, by raw user id and raw project id, for the
     * length of one {@see self::allowedAmong()} call and no longer.
     *
     * @var array<string, array<string, list<Role>>>
     */
    private array $primed = [];

    /**
     * Every role a user holds that bears on the given target.
     *
     * Passing no target asks only "what does this person hold installation-wide",
     * which is what an installation-level check needs.
     *
     * @return list<Role>
     */
    public function rolesFor(User $user, ?Project $project = null, ?string $organisationId = null): array
    {
        // Read once for a list by allowedAmong(), for this project as itself.
        if ($project !== null && ($organisationId === null || $organisationId === $project->organisation_id)
            && isset($this->primed[$user->id][$project->id])) {
            return $this->primed[$user->id][$project->id];
        }

        $organisationId ??= $project?->organisation_id;
        $inherited = self::inherited($project, $organisationId);

        return self::bearing(
            $this->held($user, $inherited === null ? [] : [$inherited], $project === null ? [] : [$project->id]),
            $inherited,
            $project?->id,
        );
    }

    /**
     * {@see self::rolesFor()} for several projects, in one read.
     *
     * @param  list<Project>  $projects
     * @return array<string, list<Role>> by raw project id, one entry for each project
     */
    public function rolesForEach(User $user, array $projects): array
    {
        if ($projects === []) {
            return [];
        }

        $organisations = array_values(array_unique(array_map(static fn (Project $project): string => $project->organisation_id, $projects)));
        $held = $this->held($user, $organisations, array_map(static fn (Project $project): string => $project->id, $projects));
        $roles = [];

        foreach ($projects as $project) {
            $roles[$project->id] = self::bearing($held, self::inherited($project, $project->organisation_id), $project->id);
        }

        return $roles;
    }

    /**
     * The organisation whose assignments reach the target, or null for none.
     *
     * §8.2.9: a project may opt out of organisation-level inheritance by a
     * single audited flag, and that flag is "the only escape from additive
     * inheritance". So the organisation's assignments are included unless
     * this specific project has opted out.
     *
     * Note the asymmetry: opting out removes the ORGANISATION's grants but
     * never the installation's. An installation owner who could be locked
     * out of a project by a project-level flag would have no way back in,
     * which is how an organisation accidentally takes a project hostage.
     */
    private static function inherited(?Project $project, ?string $organisationId): ?string
    {
        return $project === null || $project->inherit_organisation_roles ? $organisationId : null;
    }

    /**
     * The user's unexpired assignments at installation scope and on the named
     * organisations and projects.
     *
     * @param  list<string>  $organisationIds  raw 16 bytes each
     * @param  list<string>  $projectIds  raw 16 bytes each
     * @return list<object{role: string, scope_type: string, scope_id: string|null}>
     */
    private function held(User $user, array $organisationIds, array $projectIds): array
    {
        // Installation scope always applies: it is the top of the chain.
        $clauses = ['(`scope_type` = ? AND `scope_id` IS NULL)'];
        $bindings = ['installation'];

        foreach (['organisation' => $organisationIds, 'project' => $projectIds] as $scope => $ids) {
            if ($ids !== []) {
                $clauses[] = '(`scope_type` = ? AND `scope_id` IN ('.implode(', ', array_fill(0, count($ids), '?')).'))';
                $bindings = [...$bindings, $scope, ...$ids];
            }
        }

        /** @var list<object{role: string, scope_type: string, scope_id: string|null}> $rows */
        $rows = DB::select(
            'SELECT DISTINCT `role`, `scope_type`, `scope_id`
               FROM `role_assignments`
              WHERE `subject_type` = ?
                AND `subject_id` = ?
                AND (`expires_at` IS NULL OR `expires_at` > ?)
                AND ('.implode(' OR ', $clauses).')',
            array_merge(['user', $user->id, now()], $bindings),
        );

        return $rows;
    }

    /**
     * The roles among those assignments that bear on one target: the
     * installation's, the inherited organisation's and the project's own.
     *
     * @param  list<object{role: string, scope_type: string, scope_id: string|null}>  $held
     * @param  string|null  $organisationId  raw 16 bytes, null when none is inherited
     * @param  string|null  $projectId  raw 16 bytes
     * @return list<Role>
     */
    private static function bearing(array $held, ?string $organisationId, ?string $projectId): array
    {
        $roles = [];

        foreach ($held as $row) {
            $bears = match ($row->scope_type) {
                'installation' => true,
                'organisation' => $organisationId !== null && $row->scope_id === $organisationId,
                'project' => $projectId !== null && $row->scope_id === $projectId,
                default => false,
            };

            // A stored value the enum does not know is ignored rather than
            // fatal. The column is an ENUM so this needs a schema change to
            // happen at all, and failing closed on one unknown row is better
            // than denying every capability the person legitimately holds.
            $role = $bears ? Role::tryFrom($row->role) : null;

            if ($role !== null && ! in_array($role, $roles, true)) {
                $roles[] = $role;
            }
        }

        return $roles;
    }

    /**
     * Every capability a user holds **anywhere within** one organisation.
     *
     * 🛑 This is NOT an access decision and must never be used as one. It
     * answers a different question from {@see self::capabilitiesFor()}: not
     * "may you do this to that project" but "do you hold this capability at
     * all, somewhere in this organisation".
     *
     * The distinction is the whole reason it is a separate method. Folding
     * project-scope rows into `rolesFor()` would make a `project_admin` on
     * project A appear to hold administrative capability over project B — a
     * privilege escalation created by a convenience. Per-target resolution
     * stays exactly as narrow as it was.
     *
     * The one legitimate caller is token minting (§8.13.6): "a token may never
     * exceed the capabilities of the person minting it." A project admin
     * genuinely holds `project.version.publish` — at project scope — so
     * refusing to let them mint a token carrying it was wrong, and it made the
     * publish API unusable by precisely the role that should use it. So the check
     * asks that question, and
     * `App\Http\Middleware\RequireTokenCapability` still re-checks the
     * holder against the specific project on every request. Minting is broad;
     * acting is narrow.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @return list<Capability>
     */
    public function capabilitiesAnywhereIn(User $user, string $organisationId): array
    {
        /** @var list<object{role: string}> $rows */
        $rows = DB::select(
            'SELECT DISTINCT `ra`.`role`
               FROM `role_assignments` AS `ra`
              WHERE `ra`.`subject_type` = ?
                AND `ra`.`subject_id` = ?
                AND (`ra`.`expires_at` IS NULL OR `ra`.`expires_at` > ?)
                AND (
                      (`ra`.`scope_type` = ? AND `ra`.`scope_id` IS NULL)
                   OR (`ra`.`scope_type` = ? AND `ra`.`scope_id` = ?)
                   OR (`ra`.`scope_type` = ? AND `ra`.`scope_id` IN (
                          SELECT `p`.`id` FROM `projects` AS `p`
                           WHERE `p`.`organisation_id` = ? AND `p`.`deleted_at` IS NULL
                      ))
                )',
            [
                'user', $user->id, now(),
                'installation',
                'organisation', $organisationId,
                'project', $organisationId,
            ],
        );

        $capabilities = [];

        foreach ($rows as $row) {
            $role = Role::tryFrom($row->role);

            if ($role === null) {
                continue;
            }

            foreach ($role->capabilities() as $capability) {
                $capabilities[$capability->value] = $capability;
            }
        }

        return array_values($capabilities);
    }

    /**
     * 🛑 Every role this person holds, in **every** scope.
     *
     * Here because §8.13.4 attaches MFA to the role rather than
     * to the request: "required above `project_writer`". A person who
     * administers one project is an administrator, and
     * {@see self::rolesFor()} cannot answer that — it includes project-scope
     * assignments only when it is handed a project, which is correct for
     * "may they do X to this project" and wrong for "what are they".
     *
     * 🛑 Here rather than in {@see MfaEnforcement}, because this class is
     * where roles are resolved, and `ConfinedTablesTest` confines every read
     * of `role_assignments` to the classes it names (RM-231). A query written
     * anywhere else would be a second permission resolver, and the
     * first thing it would get wrong is the installation scope's NULL
     * `scope_id` — which a `WHERE scope_id = ?` silently filters away, taking
     * the installation owner with it.
     *
     * @param  string|null  $organisationId  raw 16 bytes to limit the question
     *                                       to the installation scope plus that
     *                                       organisation and its projects, or
     *                                       null for every scope anywhere
     * @return list<Role>
     */
    public function rolesAnywhere(User $user, ?string $organisationId = null): array
    {
        if ($organisationId === null) {
            /** @var list<object{role: string}> $rows */
            $rows = DB::select(
                'SELECT DISTINCT `role`
                   FROM `role_assignments`
                  WHERE `subject_type` = ?
                    AND `subject_id` = ?
                    AND (`expires_at` IS NULL OR `expires_at` > ?)',
                ['user', $user->id, now()],
            );
        } else {
            /** @var list<object{role: string}> $rows */
            $rows = DB::select(
                'SELECT DISTINCT `ra`.`role`
                   FROM `role_assignments` AS `ra`
                  WHERE `ra`.`subject_type` = ?
                    AND `ra`.`subject_id` = ?
                    AND (`ra`.`expires_at` IS NULL OR `ra`.`expires_at` > ?)
                    AND (
                          (`ra`.`scope_type` = ? AND `ra`.`scope_id` IS NULL)
                       OR (`ra`.`scope_type` = ? AND `ra`.`scope_id` = ?)
                       OR (`ra`.`scope_type` = ? AND `ra`.`scope_id` IN (
                              SELECT `p`.`id` FROM `projects` AS `p`
                               WHERE `p`.`organisation_id` = ? AND `p`.`deleted_at` IS NULL
                          ))
                    )',
                [
                    'user', $user->id, now(),
                    'installation',
                    'organisation', $organisationId,
                    'project', $organisationId,
                ],
            );
        }

        $roles = [];

        foreach ($rows as $row) {
            $role = Role::tryFrom($row->role);

            if ($role !== null) {
                $roles[$role->value] = $role;
            }
        }

        return array_values($roles);
    }

    /**
     * Every organisation this person holds a role in, by organisation scope or
     * by one of its projects.
     *
     * 🛑 Installation-scope assignments produce **no** organisation, and that
     * is right rather than a gap: an installation owner belongs to no
     * organisation in particular, so §8.13.4's per-organisation switch has
     * nothing to attach to for them. The installation switch is what covers
     * them, which is one of the reasons §8.13.4 asks for both.
     *
     * @return list<string> raw 16 bytes
     */
    public function organisationIdsFor(User $user): array
    {
        /** @var list<object{organisation_id: string|null}> $rows */
        $rows = DB::select(
            'SELECT DISTINCT `organisation_id`
               FROM `role_assignments`
              WHERE `subject_type` = ?
                AND `subject_id` = ?
                AND `organisation_id` IS NOT NULL
                AND (`expires_at` IS NULL OR `expires_at` > ?)',
            ['user', $user->id, now()],
        );

        $ids = [];

        foreach ($rows as $row) {
            if (is_string($row->organisation_id)) {
                $ids[$row->organisation_id] = $row->organisation_id;
            }
        }

        return array_values($ids);
    }

    /**
     * Every person with a role of their own in an organisation, by id: the
     * people who may join one of its teams (§8.2.3, `Teams::addMember()`).
     *
     * Here for the reason {@see self::installationOwnerIds()} gives: an
     * expired assignment is not a role, and this class is where that clause
     * lives. A group's members are not listed; they hold the group's role,
     * not one of their own.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @return list<string> raw 16 bytes
     */
    public function peopleIn(string $organisationId): array
    {
        /** @var list<object{subject_id: string}> $rows */
        $rows = DB::select(
            'SELECT DISTINCT `subject_id`
               FROM `role_assignments`
              WHERE `subject_type` = ?
                AND `organisation_id` = ?
                AND (`expires_at` IS NULL OR `expires_at` > ?)',
            ['user', $organisationId, now()],
        );

        return array_map(static fn (object $row): string => (string) $row->subject_id, $rows);
    }

    /**
     * 🛑 Every installation owner, by id.
     *
     * Read by §8.12.20's break-glass alert, which has to reach the people
     * who can act on it rather than a mailing list somebody configured once.
     *
     * Here rather than at the call site because "who holds this role" is this
     * class's single question, and a second query over `role_assignments`
     * elsewhere is a second place to forget the expiry clause — an expired
     * assignment is not a role, and an alert sent to somebody whose ownership
     * lapsed last month is a disclosure.
     *
     * @return list<string> raw 16 bytes
     */
    public function installationOwnerIds(): array
    {
        /** @var list<object{subject_id: string}> $rows */
        $rows = DB::select(
            'SELECT DISTINCT `subject_id`
               FROM `role_assignments`
              WHERE `subject_type` = ?
                AND `role` = ?
                AND `scope_type` = ?
                AND (`expires_at` IS NULL OR `expires_at` > ?)',
            ['user', Role::InstallationOwner->value, 'installation', now()],
        );

        $ids = [];

        foreach ($rows as $row) {
            /*
             * 🛑 No `is_string()` guard, unlike {@see self::organisationIdsFor()}
             * twenty lines down, and the asymmetry is the column rather than
             * carelessness: `subject_id` is `BINARY(16) NOT NULL` while
             * `organisation_id` is nullable, so there the narrowing is live and
             * here level 9 proves it always true. A guard an analyser can
             * disprove is a guard that reads as a protection and is not one.
             */
            $ids[$row->subject_id] = $row->subject_id;
        }

        return array_values($ids);
    }

    /**
     * The union of capabilities for a target.
     *
     * @return list<Capability>
     */
    public function capabilitiesFor(User $user, ?Project $project = null, ?string $organisationId = null): array
    {
        $capabilities = [];

        foreach ($this->rolesFor($user, $project, $organisationId) as $role) {
            foreach ($role->capabilities() as $capability) {
                $capabilities[$capability->value] = $capability;
            }
        }

        return array_values($capabilities);
    }

    /**
     * The projects among these on which the user holds a capability, with
     * their roles read once for the whole list.
     *
     * 🛑 Each project is still decided by the gate (§12.1), so a rule added
     * there later applies to lists too. Only the role read is shared: the
     * roles are primed for the length of this call and read back by
     * {@see self::rolesFor()}, then dropped, so nothing outlives the list.
     * Asked one project at a time, a list of an organisation's 500 projects
     * sent 500 role queries for one page view (RM-806, B20-12).
     *
     * @template TProject of Project
     *
     * @param  iterable<TProject>  $projects
     * @return list<TProject> in the order given
     */
    public function allowedAmong(User $user, Capability $capability, iterable $projects): array
    {
        $list = [];

        foreach ($projects as $project) {
            $list[] = $project;
        }

        $this->primed[$user->id] = $this->rolesForEach($user, $list);

        try {
            return array_values(array_filter(
                $list,
                static fn (Project $project): bool => $user->can($capability->value, $project) === true,
            ));
        } finally {
            unset($this->primed[$user->id]);
        }
    }

    /** Whether a user holds a capability on a target. */
    public function allows(
        User $user,
        Capability $capability,
        ?Project $project = null,
        ?string $organisationId = null,
    ): bool {
        foreach ($this->rolesFor($user, $project, $organisationId) as $role) {
            if ($role->can($capability)) {
                return true;
            }
        }

        return false;
    }
}
