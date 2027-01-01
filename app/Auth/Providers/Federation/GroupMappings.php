<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\Federation;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\Providers\AuthComponent;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\BindingRejection;
use App\Auth\Role;
use App\Auth\Scope;
use App\Support\Invalidation;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 The sole reader and writer of `provider_group_mappings` (§10.6).
 *
 * §8.12.5 is the requirement and it asks for the same rule in two places:
 *
 * > "Project-scoped bindings MUST NOT produce any dashboard role, enforced
 * > **both** as a driver capability flag **and** as a validation invariant on
 * > group mappings."
 *
 * So the refusal exists three times over, and the repetition is the point:
 *
 * 1. {@see AuthComponent::mayMapDashboardRoles()} — the
 *    capability flag, checked before a mapping is written at all;
 * 2. {@see self::add()} — the validation invariant, which refuses a `role`
 *    mapping on a project-scoped binding whatever the driver says;
 * 3. a database CHECK (`provider_group_mappings_project_scope_no_role`) — which
 *    survives a future writer who read neither.
 *
 * 🛑 And a fourth at login, in {@see ReaderProvisioning}, because a row written
 * before any of the three existed must not grant anything. §17 makes it an
 * exit criterion: "A project-scoped binding attempting to map a dashboard role
 * is rejected at validation **and** by the driver capability flag."
 *
 * ## Why the rule matters this much
 *
 * §8.12.5's own sentence says it: "A project admin controls their own IdP;
 * find-or-create-by-email would let any tenant mint an installation owner."
 * A project admin configures a binding against a directory they control — so
 * if a project-scoped binding could map a group to `installation_owner`, the
 * project admin would only have to add themselves to a group in their own
 * directory. That is not a privilege escalation bug; it is a privilege
 * escalation *feature*, and the only defence is that the capability does not
 * exist at project scope.
 */
final readonly class GroupMappings
{
    /**
     * 🛑 A cap, for the reason every other list in this schema has one.
     *
     * A provider can assert hundreds of groups and every mapping is compared
     * against every asserted group on every login. 200 keeps reconciliation
     * linear in something small.
     */
    public const int MAX_PER_BINDING = 200;

    /**
     * Add a mapping.
     *
     * @param  string  $bindingId  raw 16 bytes
     * @param  string  $bindingScopeType  installation, organisation or project
     * @param  string  $providerGroup  the claim value as the provider sends it
     * @param  string|null  $scopeId  raw 16 bytes; required for a role
     * @return string the new row's id, raw 16 bytes
     *
     * @throws BindingRefused
     */
    public function add(
        string $bindingId,
        string $bindingScopeType,
        ?string $organisationId,
        string $providerGroup,
        string $target,
        string $targetValue,
        ?Scope $scope = null,
        ?string $scopeId = null,
    ): string {
        if ($target !== 'role' && $target !== 'group') {
            throw BindingRefused::of(
                BindingRejection::ConfigInvalid,
                'a mapping targets a `role` or a `group`',
            );
        }

        if ($providerGroup === '' || mb_strlen($providerGroup) > 255) {
            throw BindingRefused::of(
                BindingRejection::ConfigInvalid,
                'the provider group name is empty or longer than 255 characters',
            );
        }

        if ($target === 'role') {
            /*
             * 🛑 §8.12.5's validation invariant. The driver capability flag is
             * checked by the caller; this is the second enforcement the
             * requirement asks for by name, and it is here rather than there
             * because a mapping can be written by an API that never loaded a
             * driver.
             */
            if ($bindingScopeType === 'project') {
                throw BindingRefused::of(
                    BindingRejection::DashboardRoleNotPermitted,
                    '🛑 §8.12.5: a project-scoped binding may not map a dashboard role',
                );
            }

            /*
             * §12.1's roles are code-enumerable, so the mapping is validated
             * against the enum rather than against a list copied into this
             * file. A `role` column ENUM in the database would be a third copy.
             */
            if (Role::tryFrom($targetValue) === null) {
                throw BindingRefused::of(
                    BindingRejection::ConfigInvalid,
                    '`'.$targetValue.'` is not one of §12.1\'s roles',
                );
            }

            if ($scope === null) {
                throw BindingRefused::of(
                    BindingRejection::ConfigInvalid,
                    'a mapped role needs a scope, because §12.1 resolves roles over the scope chain',
                );
            }

            /*
             * 🛑 An installation-scoped role mapping is the most dangerous row
             * in this table, so it is only writable from an installation-scoped
             * binding. An organisation-scoped binding mapping to
             * `installation_owner` would be the same escalation the project
             * rule forbids, one rung up.
             */
            if ($scope === Scope::Installation && $bindingScopeType !== 'installation') {
                throw BindingRefused::of(
                    BindingRejection::DashboardRoleNotPermitted,
                    'only an installation-scoped binding may map an installation-scope role',
                );
            }

            if ($scope !== Scope::Installation && $scopeId === null) {
                throw BindingRefused::of(
                    BindingRejection::ConfigInvalid,
                    'a role mapped at '.$scope->value.' scope needs the id of that scope',
                );
            }
        } elseif ($bindingScopeType === 'installation' && $organisationId === null) {
            /*
             * 🛑 RM-817, §12.3: `members` is a group "on this organisation".
             * An installation-wide binding serves every organisation, so a
             * reader group on it must say which one it is for, or the reader
             * would be a member of all of them.
             */
            throw BindingRefused::of(
                BindingRejection::ConfigInvalid,
                'a reader group on an installation-wide sign-in method names the organisation it is for',
            );
        } elseif ($scope !== null) {
            /*
             * A reader group is not scoped: it is a fact about the reader, and
             * §12.3's rules are what give it meaning per project. A scope here
             * would be a scope nothing reads.
             */
            throw BindingRefused::of(
                BindingRejection::ConfigInvalid,
                'a reader group mapping carries no scope',
            );
        }

        $live = DB::table('provider_group_mappings')->where('binding_id', $bindingId)->count();

        if ($live >= self::MAX_PER_BINDING) {
            throw BindingRefused::of(
                BindingRejection::ConfigInvalid,
                'a binding may hold at most '.self::MAX_PER_BINDING.' group mappings',
            );
        }

        $id = Uuid::toBytes(Uuid::v7());

        DB::table('provider_group_mappings')->insert([
            'id' => $id,
            'organisation_id' => $organisationId,
            'binding_id' => $bindingId,
            'binding_scope_type' => $bindingScopeType,
            'provider_group' => $providerGroup,
            'target' => $target,
            'target_value' => $targetValue,
            'scope_type' => $scope?->value,
            'scope_id' => $scope === Scope::Installation ? null : $scopeId,
            'created_at' => now()->format('Y-m-d H:i:s.v'),
            'updated_at' => now()->format('Y-m-d H:i:s.v'),
        ]);

        return $id;
    }

    /**
     * Every mapping for a binding.
     *
     * 🛑 **Not cached.** A group mapping decides who holds a dashboard role, so
     * a stale read is a stale privilege — and unlike §12.3's policy, there is
     * no epoch to key a cache on. This is read once per login, which is not a
     * hot path: §8.12.11's grant is what keeps the *serving* path free of
     * database work, and a login is already making several round trips to
     * somebody else's identity provider.
     *
     * @param  string  $bindingId  raw 16 bytes
     * @return list<array{
     *     provider_group: string,
     *     target: string,
     *     target_value: string,
     *     scope_type: ?string,
     *     scope_id: ?string,
     *     binding_scope_type: string,
     *     organisation_id: ?string,
     * }>
     */
    public function forBinding(string $bindingId): array
    {
        $out = [];

        $rows = DB::table('provider_group_mappings')
            ->where('binding_id', $bindingId)
            ->orderBy('provider_group')
            ->get(['provider_group', 'target', 'target_value', 'scope_type', 'scope_id', 'binding_scope_type', 'organisation_id']);

        foreach ($rows as $row) {
            $out[] = [
                'provider_group' => (string) $row->provider_group,
                'target' => (string) $row->target,
                'target_value' => (string) $row->target_value,
                'scope_type' => is_string($row->scope_type) ? $row->scope_type : null,
                'scope_id' => is_string($row->scope_id) ? $row->scope_id : null,
                'binding_scope_type' => (string) $row->binding_scope_type,
                'organisation_id' => is_string($row->organisation_id) ? $row->organisation_id : null,
            ];
        }

        return $out;
    }

    /**
     * Map a provider group, as an operator does (RM-502): checked, audited,
     * and effective from the next request.
     *
     * 🛑 The only writer an operator reaches. {@see self::add()} had no
     * caller outside tests, so `create_reader_and_map_groups` reconciled every
     * sign-in against an empty list and no provider reader ever reached
     * §12.3's `members` rung. And a mapped role's scope must lie inside the
     * binding's organisation: an organisation's binding naming another
     * organisation's project would hand that project's roles to this
     * organisation's directory.
     *
     * @param  string  $bindingId  raw 16 bytes
     * @param  string|null  $scopeId  raw 16 bytes, for a role at organisation or project scope
     * @param  string|null  $forOrganisation  raw 16 bytes: the organisation an installation-wide
     *                                        binding's reader group is for (RM-817)
     * @return string the mapping's id, raw 16 bytes
     *
     * @throws BindingRefused
     */
    public function map(
        string $bindingId,
        string $providerGroup,
        string $target,
        string $targetValue,
        ?Scope $scope = null,
        ?string $scopeId = null,
        ?string $actorId = null,
        ?string $forOrganisation = null,
    ): string {
        $binding = DB::table('auth_provider_bindings')->where('id', $bindingId)->first(['scope_type', 'scope_id', 'organisation_id']);

        if ($binding === null) {
            throw BindingRefused::of(BindingRejection::UnknownDriver, 'no such binding');
        }

        $organisationId = is_string($binding->organisation_id) ? $binding->organisation_id : null;

        /*
         * RM-817: a binding that belongs to an organisation maps for that one
         * only; an installation-wide binding's reader group names the
         * organisation it is for, and it must exist.
         */
        if ($forOrganisation !== null) {
            if ($organisationId !== null && $forOrganisation !== $organisationId) {
                throw BindingRefused::of(BindingRejection::ConfigInvalid, 'this sign-in method belongs to another organisation');
            }

            if (! DB::table('organisations')->where('id', $forOrganisation)->exists()) {
                throw BindingRefused::of(BindingRejection::ConfigInvalid, 'no such organisation');
            }

            $organisationId = $forOrganisation;
        }

        if ($target === 'role' && $scopeId !== null && $organisationId !== null && ! self::insideOrganisation($scope, $scopeId, $organisationId)) {
            throw BindingRefused::of(
                BindingRejection::DashboardRoleNotPermitted,
                'a mapped role\'s scope must lie inside the binding\'s own organisation',
            );
        }

        return DB::transaction(function () use ($bindingId, $binding, $organisationId, $providerGroup, $target, $targetValue, $scope, $scopeId, $actorId): string {
            $id = $this->add($bindingId, (string) $binding->scope_type, $organisationId, $providerGroup, $target, $targetValue, $scope, $scopeId);

            self::settle($binding, 'authz.group_mapping.added', $id, $actorId, ['target' => $target]);

            return $id;
        });
    }

    /**
     * Remove a mapping, as an operator does (RM-502): audited, and effective
     * from the next request.
     *
     * @param  string  $id  raw 16 bytes
     */
    public function unmap(string $id, ?string $actorId = null): bool
    {
        $row = DB::table('provider_group_mappings')->where('id', $id)->first(['binding_id']);

        if ($row === null) {
            return false;
        }

        $binding = DB::table('auth_provider_bindings')->where('id', $row->binding_id)->first(['scope_type', 'scope_id', 'organisation_id']);

        return DB::transaction(function () use ($id, $binding, $actorId): bool {
            if (! $this->remove($id)) {
                return false;
            }

            if ($binding !== null) {
                self::settle($binding, 'authz.group_mapping.removed', $id, $actorId, []);
            }

            return true;
        });
    }

    /**
     * Every mapping of a binding, with its id, for an operator to read.
     *
     * @param  string  $bindingId  raw 16 bytes
     * @return list<array{id: string, provider_group: string, target: string, target_value: string, scope_type: ?string, organisation_id: ?string}>
     */
    public function listFor(string $bindingId): array
    {
        $out = [];

        foreach (DB::table('provider_group_mappings')->where('binding_id', $bindingId)->orderBy('provider_group')
            ->get(['id', 'provider_group', 'target', 'target_value', 'scope_type', 'organisation_id']) as $row) {
            $out[] = [
                'id' => (string) $row->id,
                'provider_group' => (string) $row->provider_group,
                'target' => (string) $row->target,
                'target_value' => (string) $row->target_value,
                'scope_type' => is_string($row->scope_type) ? $row->scope_type : null,
                'organisation_id' => is_string($row->organisation_id) ? $row->organisation_id : null,
            ];
        }

        return $out;
    }

    /**
     * Whether a mapping is one of a binding's, so a caller that names the
     * binding cannot remove another's (RM-817).
     *
     * @param  string  $id  raw 16 bytes
     * @param  string  $bindingId  raw 16 bytes
     */
    public function belongsTo(string $id, string $bindingId): bool
    {
        return DB::table('provider_group_mappings')->where('id', $id)->where('binding_id', $bindingId)->exists();
    }

    /** Whether a role's organisation or project scope lies in this organisation. */
    private static function insideOrganisation(?Scope $scope, string $scopeId, string $organisationId): bool
    {
        return match ($scope) {
            Scope::Organisation => hash_equals($organisationId, $scopeId),
            Scope::Project => DB::table('projects')->where('id', $scopeId)->value('organisation_id') === $organisationId,
            default => true,
        };
    }

    /**
     * The epoch bump and the audit record, together: a mapping changes who
     * reaches `members`, from the next request.
     *
     * @param  array<string, string>  $payload
     */
    private static function settle(\stdClass $binding, string $action, string $mappingId, ?string $actorId, array $payload): void
    {
        $reach = Scope::tryFrom((string) $binding->scope_type);
        $organisationId = is_string($binding->organisation_id ?? null) ? $binding->organisation_id : null;

        if ($reach !== null) {
            Invalidation::bumpAuthzWithin(
                reach: $reach,
                scopeId: is_string($binding->scope_id ?? null) ? $binding->scope_id : null,
                cause: 'binding',
                organisationId: $organisationId,
                actorId: $actorId,
            );
        }

        Audit::record(
            action: $action,
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $organisationId,
            actorId: $actorId,
            subjectType: 'provider_group_mapping',
            subjectId: $mappingId,
            payload: $payload,
        );
    }

    /** Remove one mapping. */
    public function remove(string $id): bool
    {
        return DB::table('provider_group_mappings')->where('id', $id)->delete() === 1;
    }

    /**
     * 🛑 The groups a token asserts, from the claim the binding names.
     *
     * The claim's name is configuration because providers disagree: Keycloak
     * sends `groups`, Entra sends `roles`, Okta sends whatever the
     * administrator called it. A constant here would work against one provider.
     *
     * Two shapes are accepted — a list of strings, and a single string — because
     * both occur in the wild, and a provider sending one group as a bare string
     * is not a provider DocUp should refuse. Anything else yields no groups,
     * which fails closed: a reader with no groups gets whatever a rule gives
     * readers with no groups.
     *
     * @param  array<string, mixed>  $claims
     * @return list<string>
     */
    public static function assertedGroups(array $claims, string $claimName): array
    {
        $value = $claims[$claimName] ?? null;

        if (is_string($value)) {
            return $value === '' ? [] : [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        $groups = [];

        foreach ($value as $group) {
            if (is_string($group) && $group !== '' && ! in_array($group, $groups, true)) {
                /*
                 * 🛑 Capped in length; their number is not capped. A provider asserting
                 * a 10 KB group name is either broken or probing, and the
                 * column is 255 characters, so a longer name can never match a
                 * stored mapping anyway.
                 */
                if (mb_strlen($group) <= 255) {
                    $groups[] = $group;
                }
            }
        }

        return $groups;
    }
}
