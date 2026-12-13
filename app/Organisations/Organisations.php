<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Organisations;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\OrganisationContext;
use App\Collections\CollectionAlias;
use App\Models\Organisation;
use App\Projects\ProjectRefused;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creating a tenant (§8.2.1).
 *
 * 🛑 **The two callers cannot be the same credential family, which is why this
 * is a service and not a controller method.** Creating an organisation needs
 * `installation.organisation.create`, and §8.13.6 forbids any bearer token from
 * holding installation-scope administrative capability — so the API's token
 * surface can never reach it. The reachable paths are the dashboard's own
 * session API and §8.19.7's CLI, which run in different processes with different
 * actors, and both have to produce the same row and the same audit event.
 *
 * 🛑 **No role is assigned to the creator, deliberately.** An organisation
 * nobody administers would be unusable — except that an `installation_owner`'s
 * role assignment carries a NULL `scope_id` and therefore already reaches every
 * organisation (§12.1's additive union over the chain). Minting an `org_admin`
 * assignment here would be granting a role the operator did not ask for, in a
 * table §8.22.4 audits, and the first person to read the audit log would
 * reasonably wonder who did it.
 */
final class Organisations
{
    /** @param  OrganisationContext  $context  reads across organisations */
    public function __construct(private readonly OrganisationContext $context) {}

    /**
     * Create an organisation.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the installer did it
     *
     * @throws OrganisationRefused
     */
    public function create(
        string $slug,
        string $name,
        string $defaultTimezone = 'UTC',
        ?string $actorId = null,
    ): Organisation {
        /*
         * 🛑 The same grammar a project slug and a collection alias answer to.
         * An organisation slug stands in a URL on the dashboard origin
         * (`/organisations/<slug>/…`) and in §8.10.1's default subdomain, so a
         * second pattern here would be a second answer to one question —
         * {@see CollectionAlias::assertUsable()} says in its own docblock that
         * being pure is what lets the dashboard, the API and the importer all
         * ask it.
         */
        if (! CollectionAlias::isUsable($slug, 'projects')) {
            throw OrganisationRefused::of(OrganisationRejection::SlugUnusable, $slug);
        }

        /*
         * 🛑 Spanning all organisations, because this table IS the tenancy root
         * and there is no tenant to be inside yet. `Organisation` carries
         * `TenancyPosture::Installation` for exactly this reason, so the global
         * scope does not apply — but a caller arriving from an API request has
         * a context declared, and leaving it set would be misleading rather
         * than harmful. Declared explicitly so the intent is on the page.
         */
        return $this->context->acrossAllOrganisations(function () use ($slug, $name, $defaultTimezone, $actorId): Organisation {
            return DB::transaction(function () use ($slug, $name, $defaultTimezone, $actorId): Organisation {
                $organisation = new Organisation;

                try {
                    $organisation->forceFill([
                        'slug' => $slug,
                        'name' => $name,
                        'default_timezone' => $defaultTimezone,
                    ])->save();
                } catch (UniqueConstraintViolationException) {
                    /*
                     * From the index rather than a prior SELECT, for the reason
                     * {@see ProjectRefused} gives: two concurrent creations
                     * both pass a look-before-you-leap check and the loser gets
                     * a 500 for a condition the database stated cleanly.
                     */
                    throw OrganisationRefused::of(OrganisationRejection::SlugTaken, $slug);
                }

                Audit::record(
                    action: 'organisation.created',
                    actorType: $actorId === null ? ActorType::System : ActorType::User,
                    organisationId: $organisation->id,
                    actorId: $actorId,
                    subjectType: 'organisation',
                    subjectId: $organisation->id,
                    payload: ['slug' => $slug],
                );

                return $organisation;
            });
        });
    }
}
