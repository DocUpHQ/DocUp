<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Dashboard;

use App\Auth\RoleResolver;
use App\Models\Organisation;
use App\Models\User;

/**
 * The organisations whose dashboards a person can open.
 *
 * 🛑 One answer for the landing page and the shell's switcher (RM-318). It is
 * the question the `tenant` middleware (ResolveOrganisation) asks one slug at a time: an
 * installation-scope role bears on every organisation (§12.1's chain);
 * otherwise a role at organisation or project scope bears on that one. A
 * switcher that offered an organisation the middleware then refused would be
 * a menu of 404s.
 */
final readonly class OrganisationDirectory
{
    /** @param  RoleResolver  $roles  the roles a person holds, as one union over the scope chain */
    public function __construct(private RoleResolver $roles) {}

    /**
     * The organisations this person can open, by name.
     *
     * @return list<array{slug: string, name: string}>
     */
    public function visibleTo(User $user): array
    {
        $organisations = Organisation::query()->orderBy('name')->orderBy('slug');

        // `rolesFor()` with no target is "what does this person hold
        // installation-wide". Holding nothing there, they see only the
        // organisations a role of theirs names.
        if ($this->roles->rolesFor($user) === []) {
            $organisations->whereIn('id', $this->roles->organisationIdsFor($user));
        }

        return array_values($organisations->get()
            ->map(static fn (Organisation $organisation): array => [
                'slug' => (string) $organisation->slug,
                'name' => (string) $organisation->name,
            ])
            ->all());
    }
}
