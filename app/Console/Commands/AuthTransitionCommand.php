<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:auth:transition` — move a binding through §8.12.6's state machine
 * (RM-2, RM-22).
 *
 * 🛑 The machine is {@see Bindings::transition()}'s, unchanged: `verifying →
 * active` is refused without a passed probe and a human test login, and this
 * command has no flag that could say otherwise.
 */
final class AuthTransitionCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:auth:transition
        {binding : The binding UUID}
        {state : draft, verifying, active, degraded or disabled}
        {--as= : The e-mail of the operator to record as the actor}';

    protected $description = 'Move an authentication binding to another state (§8.12.6)';

    /** Move an authentication binding to another state (§8.12.6). */
    public function handle(Bindings $bindings, OrganisationContext $context): int
    {
        $id = Uuid::tryToBytes((string) $this->argument('binding'));
        $next = BindingState::tryFrom((string) $this->argument('state'));
        $actor = $this->actorId($this->option('as'));

        if ($next === null) {
            $this->components->error('no state "'.$this->argument('state').'"');

            return self::INVALID;
        }

        $binding = $id === null ? null : $bindings->byId($id);

        if ($id === null || $binding === null || $binding->organisationId === null || $actor === false) {
            $this->components->error('no binding '.$this->argument('binding'));

            return self::FAILURE;
        }

        try {
            $context->withinOrganisation(
                $binding->organisationId,
                fn () => $bindings->transition($id, $next, $actor),
            );
        } catch (BindingRefused $refused) {
            $this->components->error($refused->identifier().': '.$refused->getMessage());

            return self::FAILURE;
        }

        $this->components->info($binding->name.': '.$binding->state->value.' → '.$next->value);

        return self::SUCCESS;
    }
}
