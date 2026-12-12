<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Api\Presenter;
use App\Auth\OrganisationContext;
use App\Auth\Providers\ReaderCredentials;
use App\Console\Concerns\ResolvesCliSubjects;
use Illuminate\Console\Command;

/**
 * `docup:share-links:list` — a project's share links and reader tokens,
 * revoked ones included, never with a secret (RM-22).
 */
final class ShareLinkListCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:share-links:list
        {project : The project, as its UUID, organisation/project or slug}
        {--json : Machine-readable output}';

    protected $description = 'List a project\'s share links and reader tokens (§8.12.16)';

    /** List a project's share links and reader tokens (§8.12.16). */
    public function handle(ReaderCredentials $credentials, OrganisationContext $context): int
    {
        $project = $this->resolveProject($context, (string) $this->argument('project'));

        if ($project === null) {
            return self::FAILURE;
        }

        $rows = array_map(
            static fn (\stdClass $row): array => Presenter::shareCredential($row),
            $credentials->rowsForProject($project),
        );

        if ($this->option('json')) {
            $this->emitJson(['data' => $rows]);

            return self::SUCCESS;
        }

        $this->table(
            ['id', 'kind', 'label', 'expires', 'uses', 'revoked'],
            array_map(static fn (array $row): array => [
                $row['id'],
                $row['kind'],
                $row['label'],
                $row['expires_at'] ?? '—',
                (string) $row['uses'],
                $row['revoked_at'] ?? '',
            ], $rows),
        );

        return self::SUCCESS;
    }
}
