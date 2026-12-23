<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;

/**
 * 🛑 §8.9.8: no symbolic link in the artifact tree.
 *
 * The specification asks the edge to have symlink resolution disabled. nginx
 * does (`disable_symlinks on`), and Caddy's `file_server`, the default edge,
 * has no such setting and follows a link. Ingest refuses links, so neither an
 * upload nor a build can plant one; this is the check for what reaches the
 * tree by another route, an operator's rsync or a future import, where a link
 * to the application's storage would be served to whoever may read the page
 * it stands in for (RM-778, B43-7). Restore refuses links itself.
 */
final class ArtifactLinksCheck implements DoctorCheck
{
    private const string LABEL = 'Artifact tree holds no links';

    public function run(DoctorReport $report): void
    {
        $root = config('artifacts.root');

        if (! is_string($root) || $root === '' || ! is_dir($root)) {
            $report->warn(self::LABEL, 'the artifact root does not exist yet, so there is nothing to check', 'SPEC 8.9.8');

            return;
        }

        try {
            $link = self::firstLink($root);
        } catch (\UnexpectedValueException $unreadable) {
            // A directory this process cannot open: say so, rather than pass
            // a tree that was not read, or stop every other check.
            $report->warn(self::LABEL, 'part of the artifact tree could not be read, so it was not checked: '.$unreadable->getMessage(), 'SPEC 8.9.8');

            return;
        }

        if ($link !== null) {
            $report->fail(
                self::LABEL,
                "{$link} is a symbolic link. The default edge follows links, so it would serve what the link points at. "
                .'Nothing DocUp writes is a link: remove it, and find how it got there.',
                'SPEC 8.9.8',
            );

            return;
        }

        $report->pass(self::LABEL, 'no symbolic link under '.$root, 'SPEC 8.9.8');
    }

    /**
     * The first symbolic link under the root, relative to it, or null. Links
     * are not followed, and the walk stops at the first one.
     *
     * @throws \UnexpectedValueException when a directory cannot be opened
     */
    public static function firstLink(string $root): ?string
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            if ($entry->isLink()) {
                return substr($entry->getPathname(), strlen(rtrim($root, '/')) + 1);
            }
        }

        return null;
    }
}
