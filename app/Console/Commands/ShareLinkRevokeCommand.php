<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Auth\Providers\ReaderCredentials;
use App\Console\Concerns\ResolvesCliSubjects;
use Illuminate\Console\Command;

/**
 * `docup:share-links:revoke` — revoke a share link or reader token now
 * (§8.12.16; Phase 42, RM-22). The row stays, revoked, so the record keeps
 * what was issued and when it stopped working.
 */
final class ShareLinkRevokeCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:share-links:revoke
        {project : The project, as its UUID, organisation/project or slug}
        {credential : The share link or reader token UUID}
        {--as= : The e-mail of the operator to record as the actor}';

    protected $description = 'Revoke a share link or reader token (§8.12.16)';

    /** Revoke a share link or reader token (§8.12.16). */
    public function handle(ReaderCredentials $credentials, OrganisationContext $context): int
    {
        $project = $this->resolveProject($context, (string) $this->argument('project'));
        $actor = $this->actorId($this->option('as'));

        if ($project === null || $actor === false) {
            return self::FAILURE;
        }

        $row = $credentials->rowForProject($project, (string) $this->argument('credential'));

        if ($row === null) {
            $this->components->error('no share link or reader token '.$this->argument('credential').' in '.$project->slug);

            return self::FAILURE;
        }

        $credentials->revoke((string) $row->id, 'operator', $actor);
        $this->components->info('revoked');

        return self::SUCCESS;
    }
}
