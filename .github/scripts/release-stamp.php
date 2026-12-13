<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| A release tag and the tree's RELEASE file name the same release (RM-261)
|------------------------------------------------------------------------------
| `docup:upgrade` takes its stamp from the RELEASE file at the root of the
| tree, because DocUp publishes no image (SPEC 11): the checked-out tree is
| the only thing that arrives with a release's migrations. The file is what
| makes a checked-out tag upgradeable. A tag whose tree says something else
| would upgrade as another release, or not at all.
|
| Usage: php .github/scripts/release-stamp.php <tag> [<RELEASE file>]
|
| Exits 0 when the tag is a release identifier and the file says exactly the
| tag without its `v`. Exits 1 with the reason otherwise. The parser and the
| reader are the application's own, so this check and `docup:upgrade` cannot
| disagree about what a release identifier is.
*/

require __DIR__.'/../../vendor/autoload.php';

use App\Operations\ReleaseLine;

$tag = $argv[1] ?? '';
$file = $argv[2] ?? dirname(__DIR__, 2).'/RELEASE';

if (ReleaseLine::tryParse($tag) === null) {
    echo "::error::\"{$tag}\" is not a release tag. A release is tagged vMAJOR.MINOR.PATCH (SPEC 15.3).\n";

    exit(1);
}

$expected = (string) preg_replace('/^v/', '', $tag);
$stamp = ReleaseLine::stampIn($file);

if ($stamp !== $expected) {
    $says = $stamp === null ? 'that the tree is not a release' : "\"{$stamp}\"";

    echo "::error::the tag is {$tag}, but RELEASE says {$says}. "
        ."Commit RELEASE as {$expected}, then tag that commit.\n";

    exit(1);
}

echo "RELEASE says {$expected}, the release this tag names.\n";
