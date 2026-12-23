<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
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
        {--list : List the binding\'s mappings}
        {--remove= : Remove the mapping with this id}';

    protected $description = 'Map a sign-in provider\'s group to a reader group or a dashboard role, list mappings, or remove one';

    /** Map, list or remove, as the options say; one line of output per result. */
    public function handle(GroupMappings $mappings, OrganisationContext $context): int
    {
        $binding = Uuid::tryToBytes((string) $this->argument('binding'));

        if ($binding === null) {
            $this->error('The binding must be its id.');

            return self::INVALID;
        }

        if ($this->option('list') === true) {
            foreach ($context->acrossAllOrganisations(static fn (): array => $mappings->listFor($binding)) as $row) {
                $this->line(Uuid::toText($row['id'])."\t".$row['provider_group']."\t".$row['target'].'='.$row['target_value']
                    .($row['scope_type'] === null ? '' : ' at '.$row['scope_type']));
            }

            return self::SUCCESS;
        }

        $remove = $this->option('remove');

        if (is_string($remove) && $remove !== '') {
            $id = Uuid::tryToBytes($remove);
            $removed = $id !== null && $context->acrossAllOrganisations(static fn (): bool => $mappings->unmap($id));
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

        try {
            $id = $context->acrossAllOrganisations(static fn (): string => $mappings->map(
                bindingId: $binding,
                providerGroup: $group,
                target: is_string($role) ? 'role' : 'group',
                targetValue: (string) ($role ?? $readerGroup),
                scope: $scope,
                scopeId: $scopeId,
            ));
        } catch (BindingRefused $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }

        $this->line('mapping='.Uuid::toText($id));

        return self::SUCCESS;
    }
}
