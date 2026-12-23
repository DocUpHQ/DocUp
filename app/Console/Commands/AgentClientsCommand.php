<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Organisation;
use App\Models\User;
use App\OAuth\ClientApprovals;
use App\OAuth\ConnectedAgents;
use App\OAuth\EnterpriseAuthorization;
use App\OAuth\Grants;
use App\OAuth\RegisteredClients;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:agents:clients` — §8.24.13 from the shell: which AI applications an
 * organisation's readers may connect, and what is connected now. The same
 * services as the dashboard and API v3, so the same audit events.
 */
final class AgentClientsCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:agents:clients
        {organisation : The organisation, by slug or UUID}
        {--policy= : Which applications readers may connect: approved or any}
        {--days= : How many days a connection lasts, 1 to 90}
        {--identity-provider= : Let this identity provider connect applications for its people, by its id, or none}
        {--approve= : Approve a request, by its id}
        {--refuse= : Refuse a request or an approved application, by its id}
        {--register= : Register an application with this name}
        {--redirect=* : With --register, each address it may return to}
        {--confidential : With --register, give it a secret}
        {--remove= : Remove a registered application, by its id}
        {--disconnect= : End a connection, by its id}
        {--as= : The e-mail of the person making the change (required to change anything)}
        {--json : Print the result as JSON}';

    protected $description = 'Show or change which AI applications an organisation allows, and what is connected';

    /** Make the one change asked for, then show what is true. */
    public function handle(OrganisationContext $context, ClientApprovals $approvals, RegisteredClients $clients, ConnectedAgents $agents, EnterpriseAuthorization $enterprise): int
    {
        $organisation = $this->resolveOrganisation($context, (string) $this->argument('organisation'));

        if (! $organisation instanceof Organisation) {
            return self::FAILURE;
        }

        $context->for($organisation->id);
        $secret = null;

        if ($this->changes()) {
            $email = $this->option('as');
            $actor = is_string($email) && $email !== '' ? $this->resolveUser($email) : null;

            if (! $actor instanceof User) {
                $this->components->error('name the person making the change with --as (an existing account)');

                return self::FAILURE;
            }

            try {
                $secret = $this->change($organisation, $actor->id, $approvals, $clients, $agents, $enterprise);
            } catch (\InvalidArgumentException $refused) {
                $this->components->error($refused->getMessage());

                return self::FAILURE;
            }
        }

        $this->show([
            'client_policy' => ClientApprovals::policy($organisation),
            'grant_days' => Grants::days($organisation),
            'identity_provider' => $enterprise->view($organisation),
            'approvals' => $approvals->all($organisation),
            'clients' => $clients->all($organisation),
            'connections' => $agents->ofOrganisation($organisation),
        ] + ($secret === null ? [] : ['secret' => $secret]));

        return self::SUCCESS;
    }

    private function changes(): bool
    {
        foreach (['policy', 'days', 'identity-provider', 'approve', 'refuse', 'register', 'remove', 'disconnect'] as $option) {
            if (is_string($this->option($option)) && $this->option($option) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  string  $actorId  raw 16 bytes
     * @return string|null a new application's secret, shown this once
     *
     * @throws \InvalidArgumentException when a value is refused or nothing has that id
     */
    private function change(Organisation $organisation, string $actorId, ClientApprovals $approvals, RegisteredClients $clients, ConnectedAgents $agents, EnterpriseAuthorization $enterprise): ?string
    {
        $policy = $this->text('policy');
        $days = $this->text('days');

        if ($policy !== null || $days !== null) {
            if ($days !== null && ! ctype_digit($days)) {
                throw new \InvalidArgumentException('--days is a whole number.');
            }

            $approvals->configure($organisation, $policy ?? ClientApprovals::policy($organisation), $days === null ? Grants::days($organisation) : (int) $days, $actorId);
        }

        $provider = $this->text('identity-provider');

        if ($provider !== null) {
            $id = $provider === 'none' ? null : Uuid::tryToBytes($provider);

            if ($provider !== 'none' && $id === null) {
                throw new \InvalidArgumentException('--identity-provider is the id of one of the choices this command shows, or none.');
            }

            $enterprise->configure($organisation, $id, $actorId);
        }

        foreach ([
            'approve' => fn (string $id): bool => $approvals->decide($organisation, $id, true, $actorId),
            'refuse' => fn (string $id): bool => $approvals->decide($organisation, $id, false, $actorId),
            'remove' => fn (string $id): bool => $clients->delete($organisation, $id, $actorId),
            'disconnect' => fn (string $id): bool => $agents->revokeIn($organisation, $id, $actorId),
        ] as $option => $act) {
            $given = $this->text($option);
            $id = $given === null ? null : Uuid::tryToBytes($given);

            if ($given !== null && ($id === null || ! $act($id))) {
                throw new \InvalidArgumentException('nothing in '.$organisation->slug.' has the id '.$given.' for --'.$option);
            }
        }

        $name = $this->text('register');

        return $name === null ? null : $clients->create($organisation, $name, $this->listOption('redirect'), $this->option('confidential') === true, $actorId)['secret'];
    }

    private function text(string $option): ?string
    {
        $value = $this->option($option);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param  array<string, mixed>  $shown */
    private function show(array $shown): void
    {
        if ($this->option('json') === true) {
            $this->line((string) json_encode($shown, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return;
        }

        foreach ($shown as $key => $value) {
            if (! is_array($value)) {
                $this->line(sprintf('  %-16s %s', $key, is_scalar($value) ? (string) $value : ''));

                continue;
            }

            $this->line('  '.$key.($value === [] ? ': none' : ''));

            foreach ($value as $row) {
                $this->line('    '.json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
        }
    }
}
