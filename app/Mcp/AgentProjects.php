<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Access\ReaderContext;
use App\Auth\OrganisationContext;
use App\Auth\Providers\ReaderPresentation;
use App\Enums\McpPrincipalKind;
use App\Models\Project;
use App\Readers\KnownReader;
use App\Readers\ReaderResolver;
use App\Readers\SessionRecord;
use App\Serving\CanonicalLocation;
use App\Serving\CanonicalLocations;
use App\Serving\RoutingSnapshot;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotMount;

/**
 * 🛑 §8.24.7 and §8.24.8: the projects one MCP call may reach, each with the
 * mount and the reader its items are decided against.
 *
 * In this order, and each step only narrows:
 *
 *  1. **The organisation's own projects.** The endpoint is one tenant's, and
 *     nothing here reads across tenants (§8.2.1).
 *  2. **Exposure** (§8.24.1): `opt_in` exposes what is marked `exposed`,
 *     `opt_out` everything not `hidden`. A gate before `EffectiveAccess`,
 *     never instead of it.
 *  3. **The principal's reach.** A reader token reaches its own project
 *     only (§8.24.8).
 *  4. **The canonical mount**, through the routing snapshot a reader's own
 *     request to that host loads: the same `SnapshotMount`, so the decision
 *     an agent gets is the decision a reader's browser would get there
 *     (§8.24.8: "evaluated exactly as that reader would be on a documentation
 *     origin"). A project served nowhere is reached by nobody.
 *  5. **The reader**, established through the same drivers a documentation
 *     origin runs.
 *
 * What a project's reader may then read — every version, page and section —
 * is decided per item by `EffectiveAccess`, in {@see AgentGate}. A project
 * this returns is one the principal may *ask about*; whether anything in it
 * is readable is the next question, and its answer may be no.
 */
final readonly class AgentProjects
{
    /**
     * @param  AgentAccess  $access  §8.24.1's gate
     * @param  CanonicalLocations  $canonical  each project's canonical host and prefix
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, as a reader's request loads it
     * @param  ReaderResolver  $readers  the reader a credential establishes
     * @param  OrganisationContext  $context  §8.2.1's tenant scope
     */
    public function __construct(
        private AgentAccess $access,
        private CanonicalLocations $canonical,
        private RoutingSnapshotLoader $snapshots,
        private ReaderResolver $readers,
        private OrganisationContext $context,
    ) {}

    /**
     * Every project the call may ask about, by slug.
     *
     * @return list<AgentProject>
     */
    public function all(McpCall $call): array
    {
        return $this->resolve($call, $this->candidates($call, null));
    }

    /**
     * One project by slug, or null — and null for a project that does not
     * exist, is not exposed, is not this principal's, or is served nowhere,
     * alike (§8.24.7).
     */
    public function named(McpCall $call, string $slug): ?AgentProject
    {
        return $this->resolve($call, array_slice($this->candidates($call, $slug), 0, 1))[0] ?? null;
    }

    /**
     * The organisation's exposed projects the principal reaches, steps 1–3.
     *
     * @return list<Project>
     */
    private function candidates(McpCall $call, ?string $slug): array
    {
        $organisationAccess = $this->access->organisationAccess($call->organisation);

        /** @var list<Project> $projects */
        $projects = $this->context->withinOrganisation($call->organisation->id, static function () use ($slug): array {
            $query = Project::query()->orderBy('slug');

            if ($slug !== null) {
                $query->where('slug', $slug);
            }

            return $query->get()->all();
        });

        return array_values(array_filter($projects, function (Project $project) use ($call, $organisationAccess): bool {
            if (! AgentAccess::exposed($organisationAccess, $this->access->projectExposure($project))) {
                return false;
            }

            $own = $call->principal->projectId;

            return $own === null || hash_equals($own, (string) $project->id);
        }));
    }

    /**
     * Steps 4 and 5: each project with its canonical mount and the reader,
     * leaving out one that has neither.
     *
     * The hosts are loaded together, so 25 projects cost the queries one does
     * (§9.2's MCP search budget).
     *
     * @param  list<Project>  $projects
     * @return list<AgentProject>
     */
    private function resolve(McpCall $call, array $projects): array
    {
        $located = [];

        foreach ($projects as $project) {
            $location = $this->canonical->for((string) $project->id, (int) $project->routing_epoch);

            if ($location !== null) {
                $located[] = [$project, $location, (string) parse_url($location->origin, PHP_URL_HOST)];
            }
        }

        $snapshots = $this->snapshots->loadAll(array_column($located, 2));
        $known = $call->principal->userId === null && $call->principal->readerIdentityId === null
            ? null
            : $this->readers->knownOn(self::readerOn($call, ''), array_column($located, 0));
        $reachable = [];

        foreach ($located as [$project, $location, $host]) {
            $resolved = $this->at($call, $project, $location, $snapshots[$host], $known);

            if ($resolved instanceof AgentProject) {
                $reachable[] = $resolved;
            }
        }

        return $reachable;
    }

    /** One project at its canonical mount, as the principal's reader, or null. */
    private function at(McpCall $call, Project $project, CanonicalLocation $location, RoutingSnapshot $snapshot, ?KnownReader $known): ?AgentProject
    {
        $mount = null;

        foreach ($snapshot->mounts as $candidate) {
            if (hash_equals((string) $project->id, $candidate->project->id) && trim($candidate->pathPrefix, '/') === trim($location->pathPrefix, '/')) {
                $mount = $candidate;

                break;
            }
        }

        if (! $mount instanceof SnapshotMount) {
            return null;
        }

        $reader = $this->readerFor($call, $mount, $known);

        return $reader === null ? null : new AgentProject(
            $project,
            $mount,
            $location->origin,
            $reader,
            $this->access->organisationAccess($call->organisation),
            $this->access->projectExposure($project),
        );
    }

    /**
     * §8.24.8's principal as `EffectiveAccess`'s reader. A reader token is
     * presented to the reader-token driver exactly as a documentation origin
     * presents it; anonymous is anonymous.
     *
     * 🛑 A reader identity "is evaluated exactly as that reader would be on a
     * documentation origin", so it is given to the same resolver as the
     * session that reader would hold there: the grant stands in for the
     * session row, and everything else is read now. The identity's groups
     * and directory confirmation, the user's roles and break-glass, and
     * which binding vouched for them are all looked up on this request, with
     * no cache, so a group removed or a reader deprovisioned changes the next
     * answer (§10.8's `agent_grant` row: no counter, because nothing is
     * cached to invalidate). A grant naming neither a user nor an identity
     * reaches nothing.
     */
    private function readerFor(McpCall $call, SnapshotMount $mount, ?KnownReader $known): ?ReaderContext
    {
        return match ($call->principal->kind) {
            McpPrincipalKind::Anonymous => ReaderContext::anonymous(),
            McpPrincipalKind::ReaderToken => $this->readers->establishAs(
                session: null,
                project: $mount->project,
                presented: new ReaderPresentation(bearer: $call->principal->bearer),
                credentialRejected: false,
            )->context,
            McpPrincipalKind::ReaderIdentity => $known === null
                ? null
                : $this->readers->establishAs(
                    session: self::readerOn($call, $mount->project->id),
                    project: $mount->project,
                    presented: ReaderPresentation::none(),
                    credentialRejected: false,
                    known: $known,
                )->context,
        };
    }

    /** The principal as the reader's record it would have on a project's documentation origin. */
    private static function readerOn(McpCall $call, string $projectId): SessionRecord
    {
        return new SessionRecord(
            id: $call->principal->subject,
            organisationId: $call->principal->organisationId,
            projectId: $projectId,
            // No documentation origin: nothing the decision reads depends on one.
            domainId: '',
            userId: $call->principal->userId,
            readerIdentityId: $call->principal->readerIdentityId,
            groupsVouched: $call->principal->groupsVouched,
        );
    }
}
