<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
 * Writes down the header names PHP was given, for forged-headers.sh to read
 * (SPEC §8.9.5; RM-288).
 *
 * Run before the application by `auto_prepend_file`, so it sees what the edge
 * passed on and nothing the application did about it. Only a request that asks
 * for it is written down, so a healthcheck cannot replace the answer.
 */
if (($_GET['record-headers'] ?? null) === '1') {
    file_put_contents('/tmp/docup-headers', implode("\n", array_filter(
        array_map(strval(...), array_keys($_SERVER)),
        static fn (string $name): bool => str_starts_with($name, 'HTTP_'),
    ))."\n");
}
