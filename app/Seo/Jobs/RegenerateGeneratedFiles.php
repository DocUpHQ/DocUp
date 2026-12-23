<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Seo\Jobs;

use App\Auth\OrganisationContext;
use App\Models\Project;
use App\Seo\GeneratedArtifacts;
use App\Seo\RegenerateAfterAuthorisation;
use App\Support\Uuid;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rebuild the crawler files of every project a change reached (§8.12.21, §10.8).
 *
 * Queued, where {@see RegenerateAfterAuthorisation} runs in the request:
 * a sign-in method for a whole organisation, or for the installation, reaches
 * every project it has. Until this runs, `GeneratedFileController` refuses the
 * old copies, so a slow queue leaves the files absent and never stale.
 */
final class RegenerateGeneratedFiles implements ShouldQueue
{
    use Queueable;

    /** Safe to run again: it writes what is true now. */
    public int $tries = 3;

    /** One project's files take well under a second; this allows for thousands of projects. */
    public int $timeout = 3600;

    /** @var string|null UUID text; null means every organisation */
    private readonly ?string $organisationId;

    /** @param  string|null  $organisationId  raw 16 bytes; null means every organisation */
    public function __construct(?string $organisationId)
    {
        $this->organisationId = $organisationId === null ? null : Uuid::toText($organisationId);
    }

    /** Write the files of every project in reach again, from what is true now. */
    public function handle(OrganisationContext $context): void
    {
        $organisation = $this->organisationId === null ? null : Uuid::toBytes($this->organisationId);

        $context->acrossAllOrganisations(static function () use ($organisation): void {
            Project::query()
                ->when($organisation !== null, static fn ($query) => $query->where('organisation_id', $organisation))
                ->chunkById(100, static function ($projects): void {
                    foreach ($projects as $project) {
                        try {
                            GeneratedArtifacts::forProject($project);
                        } catch (\Throwable $failure) {
                            // One project's failure must not leave the others without their files.
                            report($failure);
                        }
                    }
                });
        });
    }
}
