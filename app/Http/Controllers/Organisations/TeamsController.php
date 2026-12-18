<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Auth\Capability;
use App\Auth\RoleResolver;
use App\Http\Controllers\Organisations\Concerns\ManagesTeams;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Organisations\TeamRefused;
use App\Organisations\Teams;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The organisation's teams (§8.2.3, §17 P48 D3; RM-320): list, create,
 * one team's page, rename, delete. Membership is {@see TeamMembersController}.
 *
 * Every change goes through {@see Teams}, the service `/api/v3/teams` uses,
 * so a slug the API refuses is refused here in the same words, ending with
 * the same identifier (§8.19.1). A team that still owns components or holds
 * grants is not deleted: the refusal says which (§8.7.7).
 */
final class TeamsController
{
    use ManagesTeams;

    /** @param  Teams  $teams  creates, renames and deletes teams (§8.2.3) */
    public function __construct(private readonly Teams $teams) {}

    /**
     * The list, with how many people each team has.
     *
     * @throws NotFoundHttpException when the person may not view this organisation (§8.2.2)
     */
    public function index(Request $request): Response
    {
        [$user, $organisation] = $this->teamsHolder($request, Capability::OrganisationView);

        $counts = DB::table('team_members')
            ->where('organisation_id', $organisation->id)
            ->groupBy('team_id')
            ->pluck(DB::raw('COUNT(*)'), 'team_id')
            ->all();

        return Inertia::render('Organisations/Teams', [
            'organisation' => ['slug' => (string) $organisation->slug, 'name' => (string) $organisation->name],
            'teams' => Team::query()->orderBy('name')->get()->map(static function (Team $team) use ($counts): array {
                $members = (int) ($counts[$team->id] ?? 0);

                return [
                    'name' => (string) $team->name,
                    'slug' => (string) $team->slug,
                    'members' => $members,
                    // Counted in the reader's language, which knows its own plurals.
                    'members_label' => trans_choice('dashboard.teams.members_count', $members, ['count' => $members]),
                ];
            })->values()->all(),
            'may' => ['manage' => $user->can(Capability::OrganisationTeamManage->value, $organisation->id)],
            't' => __('dashboard.teams', ['organisation' => (string) $organisation->name]),
        ]);
    }

    /**
     * Create a team and go to its page.
     *
     * @throws NotFoundHttpException when the person may not manage teams here
     */
    public function store(Request $request): RedirectResponse
    {
        [$user, $organisation] = $this->teamsHolder($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['required', 'string', 'max:80'],
        ]);

        try {
            $team = $this->teams->create($organisation->id, (string) $validated['name'], (string) $validated['slug'], $user->id);
        } catch (TeamRefused $refused) {
            return back()->withErrors(['team' => RefusalWording::team($refused->identifier())])->withInput();
        }

        return redirect('/o/'.$organisation->slug.'/teams/'.$team->slug);
    }

    /**
     * One team: its people, and who could join it.
     *
     * @throws NotFoundHttpException when the person may not view this organisation, or there is no such team
     */
    public function show(Request $request, string $organisationSlug, string $team): Response
    {
        [$user, $organisation] = $this->teamsHolder($request, Capability::OrganisationView);
        $found = $this->team($team);
        $manage = $user->can(Capability::OrganisationTeamManage->value, $organisation->id);

        $members = TeamMember::query()->where('team_id', $found->id)->orderBy('created_at')->get();
        $people = User::query()->whereIn('id', $members->pluck('user_id')->all())->get()->keyBy(
            static fn (User $u): string => bin2hex($u->id),
        );

        return Inertia::render('Organisations/Team', [
            'organisation' => ['slug' => (string) $organisation->slug, 'name' => (string) $organisation->name],
            'team' => ['name' => (string) $found->name, 'slug' => (string) $found->slug],
            'members' => $members->map(static function (TeamMember $member) use ($people): array {
                $person = $people->get(bin2hex($member->user_id));

                return [
                    'id' => (string) $member->uuid,
                    'name' => $person instanceof User ? (string) $person->name : null,
                    'email' => $person instanceof User ? (string) $person->email : null,
                ];
            })->values()->all(),
            // Only a manager is shown the people who could join: it is the
            // organisation's membership list, and reading teams is not that.
            'candidates' => $manage ? $this->candidates($organisation->id, array_values(array_map('strval', $members->pluck('user_id')->all()))) : [],
            'may' => ['manage' => $manage],
            // A key of `t.status`, flashed by the change that led here.
            'status' => $request->session()->get('status'),
            't' => __('dashboard.teams', ['organisation' => (string) $organisation->name]),
        ]);
    }

    /**
     * Rename a team, or change its short name.
     *
     * @throws NotFoundHttpException when the person may not manage teams here, or there is no such team
     */
    public function update(Request $request, string $organisationSlug, string $team): RedirectResponse
    {
        [$user, $organisation] = $this->teamsHolder($request);
        $found = $this->team($team);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['required', 'string', 'max:80'],
        ]);

        try {
            $renamed = $this->teams->rename($found, (string) $validated['name'], (string) $validated['slug'], $user->id);
        } catch (TeamRefused $refused) {
            return back()->withErrors(['team' => RefusalWording::team($refused->identifier())])->withInput();
        }

        return redirect('/o/'.$organisation->slug.'/teams/'.$renamed->slug)->with('status', 'renamed');
    }

    /**
     * Delete a team.
     *
     * @throws NotFoundHttpException when the person may not manage teams here, or there is no such team
     */
    public function destroy(Request $request, string $organisationSlug, string $team): RedirectResponse
    {
        [$user, $organisation] = $this->teamsHolder($request);

        try {
            $this->teams->delete($this->team($team), $user->id);
        } catch (TeamRefused $refused) {
            return back()->withErrors(['team' => RefusalWording::team($refused->identifier())]);
        }

        return redirect('/o/'.$organisation->slug.'/teams');
    }

    /**
     * The organisation's people who are not in the team yet: everyone with a
     * role of their own here, the test {@see Teams::addMember()} applies.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  list<string>  $already  raw user ids already in the team
     * @return list<array{id: string, name: string, email: string}>
     */
    private function candidates(string $organisationId, array $already): array
    {
        $ids = app(RoleResolver::class)->peopleIn($organisationId);

        return array_values(User::query()
            ->whereIn('id', array_values(array_diff($ids, $already)))
            ->orderBy('name')
            ->get()
            ->map(static fn (User $u): array => [
                'id' => Uuid::toText($u->id),
                'name' => (string) $u->name,
                'email' => (string) $u->email,
            ])->all());
    }
}
