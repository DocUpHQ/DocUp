<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\VersionPreview;
use App\Previews\PreviewPurge;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:previews:purge` — §8.20.4's "artifacts deleted 7 days later".
 *
 * Scheduled rather than offered as a command an operator might remember, for
 * the reason `docup:purge` gives: a retention promise nobody runs is a
 * retention promise nobody keeps, and §20.3 publishes this one as a number
 * a tenant can hold the installation to.
 *
 * 🛑 It prints a line even when it purged nothing, because the same argument
 * applies to the silence: a nightly "0 previews purged" is how an operator
 * discovers the sweep stopped three weeks ago, and it is the only way they
 * will.
 */
final class PurgePreviewsCommand extends Command
{
    protected $signature = 'docup:previews:purge
        {--json : Machine-readable output}';

    protected $description = 'Discard the artifacts of previews closed more than 7 days ago (§8.20.4)';

    /** Discard the artifacts of previews closed more than 7 days ago (§8.20.4). */
    public function handle(PreviewPurge $purge): int
    {
        $purged = $purge->sweep();

        $rows = array_map(static fn (VersionPreview $preview): array => [
            'preview' => Uuid::toText($preview->id),
            'repository' => $preview->repository_full_name,
            'number' => $preview->number,
            'closed_at' => $preview->closed_at?->toIso8601String(),
        ], $purged);

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'purged' => count($rows),
                'retention_days' => app(Retention::class)->days(RetentionClass::PreviewArtifacts),
                'previews' => $rows,
            ], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%d preview%s purged (§8.20.4: %d days after closure).',
            count($rows),
            count($rows) === 1 ? '' : 's',
            app(Retention::class)->days(RetentionClass::PreviewArtifacts),
        ));

        foreach ($rows as $row) {
            $this->line(sprintf('  %s#%d', $row['repository'], $row['number']));
        }

        return self::SUCCESS;
    }
}
