<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Auth\RoleGrants;
use App\Auth\SeparationOfDuty;
use App\Console\Concerns\KeepsJsonOutputClean;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Organisation;
use Illuminate\Console\Command;

/**
 * `docup:roles:list` — who holds which role, where, and how it was granted
 * (§8.13.1; RM-131). §8.19.7 asks for `--json` on every read
 * command.
 *
 * The listing ends with §8.13.2's separation-of-duty line, the same fact the
 * doctor reports, so an operator resolving the finding sees it change here.
 */
final class RolesListCommand extends Command
{
    use KeepsJsonOutputClean, ResolvesCliSubjects;

    protected $signature = 'docup:roles:list
        {--organisation= : Only this organisation\'s grants (and the installation\'s), by UUID or slug}
        {--json : Machine-readable output}';

    protected $description = 'List role assignments';

    /** List role assignments (§8.13.1). */
    public function handle(RoleGrants $grants, SeparationOfDuty $duty, OrganisationContext $context): int
    {
        $organisationId = null;
        $option = $this->option('organisation');

        if (is_string($option) && $option !== '') {
            $organisation = $this->resolveOrganisation($context, $option);

            if (! $organisation instanceof Organisation) {
                return self::FAILURE;
            }

            $organisationId = $organisation->id;
        }

        $listing = $context->acrossAllOrganisations(fn (): array => $grants->listing($organisationId));
        $combined = $duty->combined();

        if ($this->option('json') === true) {
            $this->emitJson(['data' => $listing, 'separation_of_duty' => ['combined' => $combined]]);

            return self::SUCCESS;
        }

        $this->table(
            ['Account', 'Role', 'Scope', 'Where', 'Source'],
            array_map(static fn (array $row): array => [
                $row['email'], $row['role'], $row['scope'], $row['scope_name'] ?? '-', $row['source'],
            ], $listing),
        );

        if ($combined > 0) {
            $this->warnAside(($combined === 1 ? 'one person holds' : $combined.' people hold')
                .' both installation_owner and installation_security_admin (SPEC 8.13.2)');
        }

        return self::SUCCESS;
    }
}
