<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Domains;

use App\Auth\OrganisationContext;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Project;
use App\Projects\Projects;
use App\Serving\HostMatcher;
use App\Serving\RoutingSnapshotLoader;
use App\Support\Origins;

/**
 * §8.10.2's first mount: `<project>.<DOCUP_DOCS_APEX>`, canonical, and proven
 * by the installation's ownership of the apex (RM-798).
 *
 * > §8.10.2/2: "The **first** domain mount created for a project — normally its
 * > default subdomain — MUST be created with `mode='canonical'`, so §8.10.3's
 * > 'exactly one canonical mount' is satisfied **from the moment a project
 * > exists** rather than only constrained to at most one."
 *
 * 🛑 **This is the row's writer.** {@see Domains::mount()} makes the first
 * mount canonical correctly, {@see HostMatcher} offers the
 * single-label candidate correctly, and {@see RoutingSnapshotLoader}
 * serves a `default_subdomain` without a proof of its own — because its
 * proof is ownership of the apex. Without a caller joining them up, a project
 * has no `domains` row, no mount, and therefore **no URL at all**: the loader
 * matches candidates against rows in `domains`, and a host with no row
 * resolves to nothing. Test files that insert the pair by hand cannot see
 * that gap; each compensates locally for the writer.
 *
 * {@see Projects::create()} is that caller, in the transaction
 * that creates the project, so a project has a URL from the moment it exists
 * on every creation path (RM-253). Only a Read the Docs subproject is created
 * without one: its first mount is under its superproject's host, where Read
 * the Docs served it (§8.21.2), and §8.2.5's `Collections::attach()` makes
 * that mount canonical.
 *
 * 🛑 This class is the **single writer** of a project's default subdomain, and
 * it is idempotent: a project that already has a canonical mount keeps it.
 */
final readonly class DefaultSubdomain
{
    /**
     * @param  Domains  $domains  where a hostname is added and mounted, so a
     *                            default subdomain takes the checks any other does
     * @param  OrganisationContext|null  $context  null for the container's; the
     *                                             host's holders are read across
     *                                             organisations (§8.10.20)
     */
    public function __construct(
        private Domains $domains = new Domains,
        private ?OrganisationContext $context = null,
    ) {}

    /**
     * Give this project its default subdomain, unless it is already served.
     *
     * Returns the canonical mount, or null when the installation has no
     * documentation apex configured (a single-origin development installation)
     * or when the host is already claimed by another organisation.
     *
     * 🛑 The cross-tenant check is here and not in {@see Domains::add()},
     * which deliberately lets a *pending* row for any host exist in any
     * organisation — §8.10.5's defence against a squatter blocking the owner.
     * That is right for a custom domain somebody must prove, and wrong for a
     * host derived mechanically from a slug: two organisations each with a
     * project called `docs` would both hold `docs.<apex>` pending, both would
     * be servable (an installation-owned apex needs no proof), and §8.9.3's
     * resolution would hand the first row found to whichever arrived. So the
     * second one is not created, and the caller reports it. The read below
     * finds a holder that has committed; the unique index on the proven host
     * catches one that has not, because a default subdomain is stored proven
     * (RM-798, B17-14).
     *
     * @throws DomainRefused when the apex itself is reserved or claimed
     */
    public function ensureFor(Project $project, ?string $actorId = null): ?DomainMount
    {
        $existing = DomainMount::query()
            ->where('project_id', $project->id)
            ->where('mode', 'canonical')
            ->first();

        if ($existing instanceof DomainMount) {
            return $existing;
        }

        $host = $this->hostFor($project);

        if ($host === null) {
            return null;
        }

        /*
         * 🛑 §8.10.20: every holder of the host, in every organisation. The
         * tenant scope hid another organisation's row from this lookup, and
         * `add()` refuses only a host somebody has proven, which a default
         * subdomain never is. So a project was mounted on a hostname another
         * organisation already held, and serving took whichever row came
         * first: two organisations on one origin.
         */
        $holders = ($this->context ?? app(OrganisationContext::class))->acrossAllOrganisations(
            static fn (): array => Domain::query()->where('host', $host)->get()->all(),
        );

        foreach ($holders as $holder) {
            if ($holder->organisation_id !== $project->organisation_id) {
                return null;
            }
        }

        if ($holders === []) {
            try {
                $domain = $this->domains->add($project->organisation_id, $host, 'default_subdomain', $actorId);
            } catch (DomainRefused $refused) {
                /*
                 * 🛑 Another organisation proved the host between the read
                 * above and this insert: the unique index on the proven
                 * host refused the second row. Reported as already held,
                 * like a holder found by the read (RM-798, B17-14).
                 */
                if ($refused->rejection === DomainRejection::HostClaimed) {
                    return null;
                }

                throw $refused;
            }
        } else {
            $domain = $holders[0];
        }

        return $this->domains->mount($domain, $project, actorId: $actorId);
    }

    /**
     * `<slug>.<apex>`, or null when no documentation apex is configured.
     *
     * 🛑 The label is the project slug verbatim, because that is what
     * {@see HostMatcher::candidates()} reads back out of the
     * hostname to find the project. A prettier label here would resolve to
     * nothing.
     */
    public function hostFor(Project $project): ?string
    {
        $origin = config('docup.origins.docs');

        if (! is_string($origin) || trim($origin) === '') {
            return null;
        }

        $apex = Origins::normalise($origin);

        if ($apex === '') {
            return null;
        }

        return Hostname::normalise($project->slug.'.'.$apex);
    }
}
