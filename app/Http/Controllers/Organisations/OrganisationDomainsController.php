<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Access\PolicyRefused;
use App\Auth\Capability;
use App\Domains\DnsRecordRows;
use App\Domains\DomainRefused;
use App\Domains\Domains;
use App\Http\Controllers\Organisations\Concerns\ManagesOrganisationDomains;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Project;
use App\Projects\ProjectListing;
use App\Projects\RefusalWording;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Serving\RoutingSnapshotLoader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The organisation's domains in the dashboard (§8.10, §17 P48 D3; RM-320).
 *
 * The project page attaches a domain to one project; this one is where the
 * organisation sees every hostname it holds, proves one before any project
 * uses it, and gives one up. Read with `organisation.view` and changed with
 * `organisation.domain.manage`, as `/api/v3/domains` splits them (§8.19.1).
 * `App\Domains\Domains` decides every change.
 */
final class OrganisationDomainsController
{
    use ManagesOrganisationDomains;

    /**
     * @param  Domains  $domains  adds and releases domains (§8.10)
     * @param  Retention  $retention  how long a released hostname is held back (§8.10.9)
     */
    public function __construct(
        private readonly Domains $domains,
        private readonly Retention $retention,
    ) {}

    /**
     * Every domain the organisation holds, the projects each serves that
     * this person may open, and the DNS record a waiting one needs.
     *
     * @throws NotFoundHttpException when the person may not view the organisation
     */
    public function index(Request $request, string $organisationSlug): Response
    {
        [$actor, $organisation] = $this->domainsHolder($request, Capability::OrganisationView);
        $manage = $actor->can(Capability::OrganisationDomainManage->value, $organisation->id) === true;

        $rows = [];
        $domains = Domain::query()->with('mounts.project')->orderBy('host')->get();

        // §12.1 for every mounted project at once, not once per mount (RM-806, B20-12).
        $mounted = [];

        foreach ($domains as $domain) {
            foreach ($domain->mounts as $mount) {
                /** @var DomainMount $mount */
                if ($mount->project instanceof Project) {
                    $mounted[$mount->project->id] = $mount->project;
                }
            }
        }

        $viewable = array_fill_keys(array_map(static fn (Project $project): string => $project->id, ProjectListing::viewable($actor, $mounted)), true);

        foreach ($domains as $domain) {
            /*
             * 🛑 The state as a reader meets it, as on the project's page
             * (ProjectAddresses, RM-319). A project's own subdomain stays
             * `pending` in `domains` for good, because its proof is the
             * installation's apex, and shown raw it told an owner that a
             * working address was waiting for a DNS record nobody can add
             * (RM-343). The edge's own predicate, so the page cannot disagree.
             */
            $serving = RoutingSnapshotLoader::canServe($domain->kind, $domain->state, $domain->verified_at?->toDateTimeString());

            $rows[] = [
                'id' => (string) $domain->uuid,
                'host' => $domain->host,
                'kind' => $domain->kind,
                'state' => $serving && $domain->state === 'pending' ? 'active' : $domain->state,
                'projects' => self::projectsFor($viewable, $domain),
                /*
                 * The records only for somebody who can act on them, but in
                 * every state (RM-343): a proved domain is re-checked daily
                 * (§8.10.6), so its records must stay published, and fixing
                 * a failing one starts from what should be there. None for
                 * the address DocUp gives a project: the installation's own
                 * DNS covers it, and there is nothing for its owner to add.
                 */
                'dns' => $manage && $domain->kind !== 'default_subdomain'
                    ? DnsRecordRows::of($domain)
                    : null,
                // §8.10.8: a domain still waiting has its record shown under the list.
                'waiting' => $manage && ! $serving && $domain->state === 'pending' && $domain->kind !== 'default_subdomain',
            ];
        }

        return Inertia::render('Organisations/Domains', [
            'organisation' => ['slug' => $organisationSlug],
            'domains' => $rows,
            'may' => ['manage' => $manage],
            // A sentence for the change that led here, already in the reader's language.
            'status' => $request->session()->get('status'),
            /*
             * §9.5.2: the shared domain wording, with this page's own on top.
             * The tombstone's length is the installation's setting, so the
             * question says what this installation will actually do.
             */
            't' => [
                ...(array) __('dashboard.domains'),
                ...(array) __('dashboard.org_domains', [
                    'organisation' => $organisation->name,
                    'days' => $this->retention->days(RetentionClass::DomainTombstones),
                ]),
            ],
        ]);
    }

    /**
     * Add a hostname to the organisation, attached to no project yet.
     *
     * @throws NotFoundHttpException when the person may not manage the organisation's domains
     * @throws ValidationException when the hostname is refused, in words
     */
    public function store(Request $request, string $organisationSlug): RedirectResponse
    {
        [$actor, $organisation] = $this->domainsHolder($request, Capability::OrganisationDomainManage);

        $validated = $request->validate(['host' => ['required', 'string', 'max:253']]);

        try {
            $domain = $this->domains->add($organisation->id, (string) $validated['host'], 'custom', $actor->id);
        } catch (DomainRefused|PolicyRefused $refused) {
            throw ValidationException::withMessages(['host' => RefusalWording::domain($refused->identifier())]);
        }

        return back()->with('status', (string) __('dashboard.org_domains.added', ['host' => $domain->host]));
    }

    /**
     * 🛑 §8.10.9: give a hostname up. It goes into a tombstone that only
     * this organisation may reclaim from, for the retention period, so the
     * CNAME left behind cannot be claimed by somebody else.
     *
     * @throws NotFoundHttpException when the person may not manage the organisation's domains, or there is no such domain
     */
    public function destroy(Request $request, string $organisationSlug, string $domain): RedirectResponse
    {
        [$actor] = $this->domainsHolder($request, Capability::OrganisationDomainManage);
        $resolved = $this->ownDomain($domain);

        $tombstone = $this->domains->release($resolved, $actor->id);

        // RM-499: a hostname nobody proved leaves no hold, and the sentence says so.
        if ($tombstone === null) {
            return back()->with('status', (string) __('dashboard.org_domains.released_unproven', ['host' => $resolved->host]));
        }

        return back()->with('status', (string) __('dashboard.org_domains.released', [
            'host' => $resolved->host,
            'until' => $tombstone->expires_at?->toDateString() ?? '',
        ]));
    }

    /**
     * The projects a domain serves that this person may open, each once.
     *
     * 🛑 A project the person may not open is left out rather than named:
     * its name is not theirs to learn from a list of hostnames (§8.2.2).
     *
     * @param  array<string, true>  $viewable  the raw ids of the projects this person may view
     * @return list<array{slug: string, name: string}>
     */
    private static function projectsFor(array $viewable, Domain $domain): array
    {
        $projects = [];

        foreach ($domain->mounts as $mount) {
            /** @var DomainMount $mount */
            $project = $mount->project;

            if ($project instanceof Project && ! isset($projects[$project->slug]) && isset($viewable[$project->id])) {
                $projects[$project->slug] = ['slug' => (string) $project->slug, 'name' => (string) $project->name];
            }
        }

        return array_values($projects);
    }
}
