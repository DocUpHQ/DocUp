<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:auth:delete` — delete a binding nothing depends on (Phase 42, RM-2,
 * RM-22). A binding that credentials or identities still refer to is refused
 * by {@see Bindings::delete()}, as through the API.
 */
final class AuthDeleteCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:auth:delete
        {binding : The binding UUID}
        {--as= : The e-mail of the operator to record as the actor}';

    protected $description = 'Delete an authentication binding nothing depends on (§8.12.2)';

    /** Delete an authentication binding nothing depends on (§8.12.2). */
    public function handle(Bindings $bindings, OrganisationContext $context): int
    {
        $id = Uuid::tryToBytes((string) $this->argument('binding'));
        $actor = $this->actorId($this->option('as'));
        $binding = $id === null ? null : $bindings->byId($id);

        if ($id === null || $binding === null || $binding->organisationId === null || $actor === false) {
            $this->components->error('no binding '.$this->argument('binding'));

            return self::FAILURE;
        }

        try {
            $context->withinOrganisation($binding->organisationId, fn () => $bindings->delete($id, $actor));
        } catch (BindingRefused $refused) {
            $this->components->error($refused->identifier().': '.$refused->getMessage());

            return self::FAILURE;
        }

        $this->components->info('binding '.$binding->name.' deleted');

        return self::SUCCESS;
    }
}
