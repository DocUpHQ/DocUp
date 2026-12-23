<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Organisations;

use App\Auth\Exceptions\RoleGrantRefused;
use App\Auth\OrganisationContext;
use App\Auth\RoleGrants;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 An organisation and its first administrator, together or not at all
 * (§8.2.1, §12.1; RM-22, RM-321).
 *
 * {@see Organisations::create()} grants nobody anything. An installation
 * owner's role reaches every organisation (§12.1: `Role` gives it the
 * organisation administrator's capabilities everywhere), but nobody else's
 * does, so an organisation created on its own is one that its own people
 * cannot open, invite into or administer (RM-794, B07-17: this said the
 * owner's role did not reach inside it). `docup:organisations:create` always seated an administrator
 * after creating it; the session API's `POST /api/v3/organisations` did not,
 * so an owner who used it was left with an organisation they could not enter.
 * The dashboard's create form would have inherited that.
 *
 * One class for all three surfaces, so they cannot differ again, and one
 * transaction, so a refused grant leaves no organisation without an
 * administrator behind it.
 */
final class OrganisationFounding
{
    /**
     * @param  Organisations  $organisations  creates the tenant
     * @param  RoleGrants  $grants  seats its first administrator
     * @param  OrganisationContext  $context  the tenant the grant is recorded in
     */
    public function __construct(
        private readonly Organisations $organisations,
        private readonly RoleGrants $grants,
        private readonly OrganisationContext $context,
    ) {}

    /**
     * Create an organisation and make `$administrator` its `org_admin`.
     *
     * @param  User  $founder  who creates it; must hold `installation.organisation.create`
     * @param  User  $administrator  who becomes its first `org_admin`, usually the founder
     * @param  string  $slug  the organisation's address segment
     * @param  string  $name  its display name
     * @param  string  $defaultTimezone  an IANA zone
     * @return Organisation the new organisation
     *
     * @throws OrganisationRefused when the slug is unusable or taken
     * @throws RoleGrantRefused when the founder may not create organisations
     */
    public function found(User $founder, User $administrator, string $slug, string $name, string $defaultTimezone = 'UTC'): Organisation
    {
        return DB::transaction(function () use ($founder, $administrator, $slug, $name, $defaultTimezone): Organisation {
            $organisation = $this->organisations->create(
                slug: $slug,
                name: $name,
                defaultTimezone: $defaultTimezone,
                actorId: $founder->id,
            );

            $this->context->for($organisation->id);

            try {
                $this->grants->grantFirstAdministrator($founder, $administrator, $organisation);
            } finally {
                $this->context->forget();
            }

            return $organisation;
        });
    }
}
