<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Operations — backup, restore and upgrade (§15.2, §15.3)
|--------------------------------------------------------------------------
|
| The operator-facing side of running this installation. 🛑 Deliberately thin:
| what `docup:backup` knows that a snapshot tool does not is the backup SET and
| its ORDER, and those are declared in `App\Operations\BackupItem` rather than
| here — a configurable backup set is a backup set an operator can make
| incomplete, and §15.2 calls the interdependence the hard part.
|
| So this block holds only what genuinely varies per installation: where
| backups are written.
|
*/

return [

    'backup' => [

        /*
         * Where `docup:backup` writes when `--destination` is not given. A
         * UTC timestamp directory is created inside it per run.
         *
         * 🛑 NOT under `storage/`, and not inside the artifact root. A backup
         * written beneath the tree it is backing up grows on every run and is
         * copied into the next backup; a backup under `storage/` is inside the
         * application directory the production image mounts read-only except
         * for cache and sessions (deploy/Dockerfile), so the first run on a
         * real deployment would fail on a permission the operator cannot see.
         *
         * The default sits beside the artifact root so that one mount, one
         * volume or one snapshot schedule covers the data and its backups —
         * which is also the argument for putting it somewhere ELSE on a host
         * that has a second disk. An operator with one should use it: a backup
         * on the same disk as the database survives a mistake and not a drive.
         */
        'destination' => env('DOCUP_BACKUP_ROOT', '/var/lib/docup/backups'),

    ],

];
