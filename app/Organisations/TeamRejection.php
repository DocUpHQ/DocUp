<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Organisations;

use App\Composition\MountPolicy;

/**
 * Why a team write was declined (§8.2.3).
 *
 * The identifiers are part of the public contract once shipped (§8.1.11):
 * §8.19.1's OpenAPI document names them.
 */
enum TeamRejection: string
{
    /** The same grammar an organisation slug and a collection alias answer to. */
    case SlugUnusable = 'team.slug_unusable';

    /** Reported from the unique index, never from a prior SELECT. */
    case SlugTaken = 'team.slug_taken';

    /**
     * 🛑 The user has no role reaching this organisation.
     *
     * Users are installation-scoped (one human, many tenants), so a user id
     * alone is not evidence of belonging here. Without this, an organisation
     * admin could add any user in the installation to a team by id — which is
     * both a membership oracle for the whole user table and, through
     * {@see MountPolicy::permitsActor()}, a grant of mount
     * permission on that team's components. §8.2.3's order is invite, role,
     * team.
     */
    case UserNotInOrganisation = 'team.user_not_in_organisation';

    /** Already a member; the unique index says so. */
    case AlreadyMember = 'team.already_member';

    /**
     * 🛑 The team still owns components, and deleting it would widen who may
     * mount them.
     *
     * `components.owner_team_id` is `ON DELETE SET NULL`, and a null owner
     * means "organisation-owned, which every project admin may mount"
     * (§8.7.8). So a team deletion is the one write that can turn a component
     * nobody outside one team could mount into a component anybody can, with
     * no audit event that says so — the row simply stops saying who owned it.
     * Reassign ownership first.
     */
    case StillOwnsComponents = 'team.still_owns_components';

    /**
     * The team still holds component grants.
     *
     * `component_grants.team_id` cascades, so these rows disappear silently on
     * deletion. That is the correct database behaviour and the wrong operator
     * experience: §8.7.8's grants are an audited record of who was permitted
     * to mount what, and they should be revoked deliberately rather than
     * swept up by an unrelated act.
     */
    case StillHoldsGrants = 'team.still_holds_grants';
}
