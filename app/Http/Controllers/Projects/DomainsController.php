<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Access\PolicyRefused;
use App\Auth\Capability;
use App\Domains\DnsRecordRows;
use App\Domains\DomainRefused;
use App\Domains\Domains;
use App\Domains\Hostname;
use App\Http\Controllers\Projects\Concerns\ManagesProjectDomains;
use App\Http\Controllers\Projects\Concerns\ResolvesProjectSubjects;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Project;
use App\Projects\ProjectAddresses;
use App\Projects\ProjectNavigation;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use App\Tls\PermittedHosts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The addresses a project is served at, in the dashboard (§8.10, §17 P48 D2;
 * RM-319).
 *
 * The list is the project's mounts: its default subdomain and any custom
 * domain. Adding one here is the API's two calls made together, a domain
 * added to the organisation ({@see Domains::add()}) and this project mounted
 * at its root ({@see Domains::mount()}), because that is what somebody on a
 * project's page means by "use my own domain". 🛑 Every rule is still
 * {@see Domains}': the reserved names, §8.10.5's claim check, §8.10.9's
 * tombstones, §8.10.20's shared-origin refusals. A domain added here is
 * unproven, and §8.10.4 serves nothing from it until its DNS record is found.
 *
 * `organisation.domain.manage` for every change, as the API's routes ask: a
 * hostname belongs to the organisation, not to the project it points at. The
 * routes put the changes in §8.13.5's five-minute window.
 */
final class DomainsController
{
    use ManagesProjectDomains;
    use ResolvesProjectSubjects;

    /**
     * @param  Domains  $domains  the one place a hostname is added, mounted and removed
     * @param  ProjectAddresses  $addresses  where the project is served
     */
    public function __construct(
        private readonly Domains $domains,
        private readonly ProjectAddresses $addresses,
    ) {}

    /** The project's addresses, and the DNS record each unproven one waits for. */
    public function index(Request $request, string $organisationSlug, Project $project): Response
    {
        $actor = $this->authorised($request, $project, Capability::ProjectView);
        $mayManage = $actor->can(Capability::OrganisationDomainManage->value, $project->organisation_id) === true;

        $rows = [];

        foreach ($this->addresses->of($project) as $address) {
            $domain = Domain::query()->whereKey(Uuid::toBytes($address['domain']))->first();

            $rows[] = [
                ...$address,
                /*
                 * §8.10.8's records, only for somebody who may act on them,
                 * in every state (RM-343): a proved domain is re-checked
                 * daily (§8.10.6), so its records must stay published. The
                 * verification token is published in DNS by design, so this
                 * is not a secret; it is simply nobody else's business. None
                 * for a project's own subdomain, which the installation's
                 * apex proves and which has no record for its owner to add.
                 */
                'dns' => $mayManage && $domain instanceof Domain && $domain->kind !== 'default_subdomain'
                    ? DnsRecordRows::of($domain)
                    : null,
                // A domain still waiting has its record shown under the list.
                'waiting' => $mayManage && ! $address['serving'] && $domain instanceof Domain
                    && $domain->state === 'pending' && $domain->kind !== 'default_subdomain',
            ];
        }

        return Inertia::render('Projects/Domains', [
            'nav' => ProjectNavigation::for($actor, $organisationSlug, $project, 'domains'),
            'organisation' => ['slug' => $organisationSlug],
            'project' => ['uuid' => $project->uuid, 'slug' => $project->slug, 'name' => $project->name],
            'addresses' => $rows,
            'may' => ['manage' => $mayManage],
            // §9.5.2: the page's copy comes from the message file (RM-71).
            't' => __('dashboard.domains'),
        ]);
    }

    /**
     * Add a custom domain and serve this project at it.
     *
     * A hostname the organisation already holds is mounted, not added twice:
     * a domain can carry more than one project (§8.10.20), and the person
     * adding it to a second one should not have to know it was there.
     *
     * @throws ValidationException when the hostname or the mount is refused
     */
    public function store(Request $request, string $organisationSlug, Project $project): RedirectResponse
    {
        $actor = $this->managing($request, $project);

        $validated = $request->validate([
            'host' => ['required', 'string', 'max:253'],
        ]);

        try {
            $host = Hostname::normalise((string) $validated['host']);

            /*
             * 🛑 One transaction, so a refused mount undoes the domain it
             * added. At the project's domain limit the hostname was refused
             * on the page and still held, pending, with a ledger entry saying
             * it was claimed (RM-806, B21-17).
             */
            $domain = DB::transaction(function () use ($host, $project, $actor): Domain {
                $domain = Domain::query()->where('host', $host)->first()
                    ?? $this->domains->add($project->organisation_id, $host, 'custom', $actor->id);

                $this->domains->mount(domain: $domain, project: $project, actorId: $actor->id);

                return $domain;
            });
        } catch (DomainRefused|PolicyRefused $refused) {
            throw ValidationException::withMessages(['host' => RefusalWording::domain($refused->identifier())]);
        }

        // Again after the commit: the services invalidated before it, and a handshake in between cached the old set.
        PermittedHosts::invalidate();

        return back()->with('status', (string) __(
            $domain->state === 'pending' ? 'dashboard.domains.added_pending' : 'dashboard.domains.added',
            ['host' => $domain->host],
        ));
    }

    /**
     * Stop serving this project at one address.
     *
     * The hostname stays the organisation's: releasing it starts §8.10.9's
     * ninety days, which is a decision about the domain and not about this
     * project.
     */
    public function destroy(Request $request, string $organisationSlug, Project $project, string $mount): RedirectResponse
    {
        $actor = $this->managing($request, $project);

        $id = Uuid::tryToBytes($mount);
        $resolved = $id === null
            ? null
            : DomainMount::query()->where('project_id', $project->id)->whereKey($id)->first();

        abort_unless($resolved instanceof DomainMount, 404);

        $host = (string) $resolved->domain?->host;

        $this->domains->unmount($resolved, $actor->id);

        return back()->with('status', (string) __('dashboard.domains.removed', ['host' => $host]));
    }
}
