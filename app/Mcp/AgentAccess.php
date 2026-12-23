<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Organisation;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.24.1's three levels of agent access, and the narrowing gate they form.
 *
 * > "Agent access MUST be off until it is turned on at each level … Exposure
 * > only narrows (§8.12.8). Every change is audited."
 *
 * The gate runs **before** `EffectiveAccess` and never instead of it: a
 * project an organisation exposes is still read only as far as its reader
 * policy lets this principal read it. Hidden is "not found", never "denied".
 *
 * Nothing here is cached (§10.8's `agent_grant` row: no positive cache, one
 * request), so turning access off takes effect on the next request.
 */
final readonly class AgentAccess
{
    /** The organisation's choice, closed first. */
    public const array ORGANISATION = ['off', 'opt_in', 'opt_out'];

    /** A project's choice. */
    public const array PROJECT = ['inherit', 'exposed', 'hidden'];

    /** Whether the operator has turned MCP on for this installation. */
    public static function installationEnabled(): bool
    {
        return app(McpSettings::class)->current()['enabled'];
    }

    /** Whether the operator allows anonymous agents. Never true while MCP is off. */
    public static function anonymousAllowed(): bool
    {
        $settings = app(McpSettings::class)->current();

        return $settings['enabled'] && $settings['anonymous'];
    }

    /**
     * The organisation an endpoint serves, or null when the endpoint does not
     * exist **or is switched off**. 🛑 The two are one answer (§8.24.2): an
     * endpoint that is disabled "answers exactly as an unknown organisation
     * does", so nothing a caller sees says which.
     */
    public function endpointOrganisation(string $slug): ?Organisation
    {
        if (! self::installationEnabled()) {
            return null;
        }

        $organisation = Organisation::query()->where('slug', $slug)->first();

        if (! $organisation instanceof Organisation || $this->organisationAccess($organisation) === 'off') {
            return null;
        }

        return $organisation;
    }

    /** The organisation's own choice, `off` when it holds anything unexpected. */
    public function organisationAccess(Organisation $organisation): string
    {
        $value = $organisation->getAttribute('agent_access');

        return is_string($value) && in_array($value, self::ORGANISATION, true) ? $value : 'off';
    }

    /** The project's own choice, `inherit` when it holds anything unexpected. */
    public function projectExposure(Project $project): string
    {
        $value = $project->getAttribute('agent_exposure');

        return is_string($value) && in_array($value, self::PROJECT, true) ? $value : 'inherit';
    }

    /**
     * 🛑 Whether a project is exposed to agents at all: the gate, before any
     * reader rule. `opt_in` exposes only what is marked `exposed`; `opt_out`
     * exposes everything not marked `hidden`; `off` exposes nothing.
     */
    public static function exposed(string $organisationAccess, string $projectExposure): bool
    {
        return match ($organisationAccess) {
            'opt_in' => $projectExposure === 'exposed',
            'opt_out' => $projectExposure !== 'hidden',
            default => false,
        };
    }

    /**
     * 🛑 §8.24.7's agent channel: an agent may read an item exactly when the
     * project is exposed AND its reader may read the item. Exposure narrows;
     * it never stands in for the reader's decision, and the reader's decision
     * never reaches past exposure.
     *
     * Every item an MCP tool returns is decided here, after
     * {@see self::exposed()} has already filtered the project list, so a path
     * that skipped the list still cannot admit an unexposed project's item.
     * The decision-table test sweeps this function against every case of
     * §12.3's table.
     *
     * @param  bool  $readerMayRead  `EffectiveAccess`'s outcome for the reader at this item
     */
    public static function admits(string $organisationAccess, string $projectExposure, bool $readerMayRead): bool
    {
        return self::exposed($organisationAccess, $projectExposure) && $readerMayRead;
    }

    /**
     * Change an organisation's agent access, audited.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws \InvalidArgumentException for a value that is not one of {@see self::ORGANISATION}
     */
    public function setOrganisation(Organisation $organisation, string $access, ?string $actorId): void
    {
        if (! in_array($access, self::ORGANISATION, true)) {
            throw new \InvalidArgumentException('Agent access is off, opt_in or opt_out.');
        }

        $before = $this->organisationAccess($organisation);

        DB::transaction(function () use ($organisation, $access, $before, $actorId): void {
            DB::table('organisations')->where('id', $organisation->id)->update(['agent_access' => $access]);

            Audit::record(
                action: 'organisation.agent_access_updated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisation->id,
                actorId: $actorId,
                subjectType: 'organisation',
                subjectId: $organisation->id,
                reasonCode: $actorId === null ? 'changed_by_operator' : 'changed_by_administrator',
                payload: ['before' => $before, 'after' => $access],
            );
        });

        $organisation->setAttribute('agent_access', $access);
    }

    /**
     * Change a project's agent exposure, audited.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws \InvalidArgumentException for a value that is not one of {@see self::PROJECT}
     */
    public function setProject(Project $project, string $exposure, ?string $actorId): void
    {
        if (! in_array($exposure, self::PROJECT, true)) {
            throw new \InvalidArgumentException('Agent exposure is inherit, exposed or hidden.');
        }

        $before = $this->projectExposure($project);

        DB::transaction(function () use ($project, $exposure, $before, $actorId): void {
            DB::table('projects')->where('id', $project->id)->update(['agent_exposure' => $exposure]);

            Audit::record(
                action: 'project.agent_exposure_updated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actorId,
                subjectType: 'project',
                subjectId: $project->id,
                reasonCode: $actorId === null ? 'changed_by_operator' : 'changed_by_administrator',
                payload: ['before' => $before, 'after' => $exposure],
            );
        });

        $project->setAttribute('agent_exposure', $exposure);
    }
}
