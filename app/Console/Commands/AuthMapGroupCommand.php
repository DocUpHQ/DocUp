<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Federation\GroupMappings;
use App\Auth\Scope;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * §8.13.7 (RM-502): map a provider's group to a reader group or a dashboard
 * role, list a binding's mappings, or remove one.
 *
 * `create_reader_and_map_groups` and `map_groups_to_roles` read these
 * mappings at every sign-in, and nothing could write one, so the guide's
 * "then map each directory group" step had no way to be done. Each change is
 * audited and takes effect from the next request.
 */
final class AuthMapGroupCommand extends Command
{
    protected $signature = 'docup:auth:map-group
        {binding : The binding\'s id}
        {provider_group? : The group as the provider names it}
        {--reader-group= : Map it to this reader group, which reader rules can name}
        {--role= : Or map it to this dashboard role}
        {--scope= : With --role: organisation, project or installation}
        {--scope-id= : With --role at organisation or project scope: that organisation\'s or project\'s id}
        {--organisation= : With --reader-group on an installation-wide method: the id of the organisation the group is for}
        {--list : List the binding\'s mappings}
        {--remove= : Remove the mapping with this id}';

    protected $description = 'Map a sign-in provider\'s group to a reader group or a dashboard role, list mappings, or remove one';

    /** Map, list or remove, as the options say; one line of output per result. */
    public function handle(GroupMappings $mappings): int
    {
        $binding = Uuid::tryToBytes((string) $this->argument('binding'));

        if ($binding === null) {
            $this->error('The binding must be its id.');

            return self::INVALID;
        }

        if ($this->option('list') === true) {
            foreach ($mappings->listFor($binding) as $row) {
                $this->line(Uuid::toText($row['id'])."\t".$row['provider_group']."\t".$row['target'].'='.$row['target_value']
                    .($row['scope_type'] === null ? '' : ' at '.$row['scope_type'])
                    .($row['target'] === 'group' && $row['organisation_id'] !== null ? ' for '.Uuid::toText($row['organisation_id']) : ''));
            }

            return self::SUCCESS;
        }

        $remove = $this->option('remove');

        if (is_string($remove) && $remove !== '') {
            $id = Uuid::tryToBytes($remove);
            $removed = $id !== null && $mappings->unmap($id);
            $this->line('removed='.($removed ? 'yes' : 'no'));

            return $removed ? self::SUCCESS : self::FAILURE;
        }

        $group = $this->argument('provider_group');
        $readerGroup = $this->option('reader-group');
        $role = $this->option('role');

        if (! is_string($group) || $group === '' || (is_string($readerGroup) === is_string($role))) {
            $this->error('Name the provider group, and exactly one of --reader-group or --role.');

            return self::INVALID;
        }

        $scope = is_string($this->option('scope')) ? Scope::tryFrom($this->option('scope')) : null;
        $scopeId = is_string($this->option('scope-id')) ? Uuid::tryToBytes($this->option('scope-id')) : null;
        $organisation = $this->option('organisation');
        $forOrganisation = is_string($organisation) && $organisation !== '' ? Uuid::tryToBytes($organisation) : null;

        if (is_string($organisation) && $organisation !== '' && $forOrganisation === null) {
            $this->error('The organisation must be its id.');

            return self::INVALID;
        }

        try {
            /*
             * Called directly, not through OrganisationContext: GroupMappings
             * reads and writes with the query builder, which no tenancy scope
             * touches, and the generic helper would merge this value's taint
             * with every other caller's (Psalm).
             */
            $id = $mappings->map(
                bindingId: $binding,
                providerGroup: $group,
                target: is_string($role) ? 'role' : 'group',
                targetValue: (string) ($role ?? $readerGroup),
                scope: $scope,
                scopeId: $scopeId,
                forOrganisation: $forOrganisation,
            );
        } catch (BindingRefused $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }

        $this->line('mapping='.Uuid::toText($id));

        return self::SUCCESS;
    }
}
