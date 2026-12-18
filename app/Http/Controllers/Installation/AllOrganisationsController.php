<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Auth\Capability;
use App\Auth\Exceptions\RoleGrantRefused;
use App\Auth\OrganisationContext;
use App\Http\Controllers\Controller;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Organisations\OrganisationFounding;
use App\Organisations\OrganisationRefused;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Every organisation on the installation, and a form to create one, for the
 * person who may create them (§8.2.1, RM-321).
 *
 * - **Session only.** `installation.organisation.create` is installation
 *   administrative, and §8.13.6 forbids any token holding it. The same action
 *   on the API is the session-authenticated `POST /api/v3/organisations`, and
 *   on the host `docup:organisations:create`; all three found the organisation
 *   through {@see OrganisationFounding}, so each one gets an administrator.
 * - **The creator becomes its administrator**, because an organisation
 *   nobody holds a role in cannot be entered (§12.1).
 * - **Step-up** on the create, as on every other administrative change.
 * - 404 for anyone else: the page's existence is nobody else's business.
 */
final class AllOrganisationsController extends Controller
{
    /** Organisations a page shows. */
    private const int PAGE = 50;

    /**
     * @param  OrganisationFounding  $founding  creates an organisation with its first administrator
     * @param  OrganisationContext  $context  spans every organisation to count their projects
     */
    public function __construct(
        private readonly OrganisationFounding $founding,
        private readonly OrganisationContext $context,
    ) {}

    /**
     * The list, by name and a page at a time, with each organisation's project count.
     *
     * @throws NotFoundHttpException for anyone who may not create organisations
     */
    public function index(Request $request): Response
    {
        $this->creator($request);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $search = trim((string) ($validated['q'] ?? ''));

        /*
         * By name, a page at a time, with a search on name or address: an
         * installation can hold hundreds of organisations, and a list of all
         * of them is a page nobody can find one on.
         */
        $query = Organisation::query()->orderBy('name')->orderBy('slug');

        if ($search !== '') {
            // The text as typed, not a pattern: `%` and `_` match themselves.
            $like = '%'.addcslashes($search, '\\%_').'%';
            $query->where(static fn ($q) => $q->where('name', 'like', $like)->orWhere('slug', 'like', $like));
        }

        $page = $query->paginate(self::PAGE)->withQueryString();
        /** @var list<Organisation> $organisations */
        $organisations = array_values($page->items());

        /*
         * Counted across every tenant on purpose: this page is about the
         * installation, and the person reading it may hold no role in most of
         * the organisations it lists. Only the counts leave the span, never a
         * project's name, and only for the organisations on this page.
         */
        $ids = array_map(static fn (Organisation $organisation): string => $organisation->id, $organisations);
        $counts = $ids === [] ? [] : $this->context->acrossAllOrganisations(
            static fn (): array => Project::query()
                ->whereIn('organisation_id', $ids)
                ->selectRaw('organisation_id, count(*) as projects')
                ->groupBy('organisation_id')
                ->pluck('projects', 'organisation_id')
                ->all(),
        );

        return Inertia::render('Installation/Organisations', [
            'organisations' => array_map(static fn (Organisation $organisation): array => [
                'id' => Uuid::toText($organisation->id),
                'slug' => (string) $organisation->slug,
                'name' => (string) $organisation->name,
                'projects' => (int) ($counts[$organisation->id] ?? 0),
                'timezone' => (string) $organisation->default_timezone,
                'created_at' => $organisation->created_at?->format('Y-m-d'),
            ], $organisations),
            'pages' => [
                'current' => $page->currentPage(),
                'last' => $page->lastPage(),
                'total' => $page->total(),
                'previous' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
            'search' => $search,
            'timezones' => \DateTimeZone::listIdentifiers(),
            'status' => $request->session()->get('status'),
            't' => __('dashboard.installation_organisations'),
        ]);
    }

    /**
     * Create an organisation, with the person creating it as its administrator,
     * and open it.
     *
     * @throws NotFoundHttpException for anyone who may not create organisations
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $this->creator($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'slug' => ['required', 'string', 'max:64'],
            'default_timezone' => ['required', 'string', 'timezone'],
        ]);

        try {
            $organisation = $this->founding->found(
                founder: $user,
                administrator: $user,
                slug: (string) $validated['slug'],
                name: (string) $validated['name'],
                defaultTimezone: (string) $validated['default_timezone'],
            );
        } catch (OrganisationRefused|RoleGrantRefused $refused) {
            return back()->withInput()->withErrors(['slug' => RefusalWording::organisation($refused->identifier())]);
        }

        return redirect('/o/'.$organisation->slug)
            ->with('status', __('dashboard.installation_organisations.created', ['name' => $organisation->name]));
    }

    /**
     * The signed-in person, if they may create organisations.
     *
     * @throws NotFoundHttpException otherwise
     */
    private function creator(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->can(Capability::InstallationOrganisationCreate->value), 404);

        return $user;
    }
}
