<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Serving\SnapshotVersion;

/**
 * §8.24.5's resource URIs: `docup://<organisation>/<project>/<language>/<version>/<path>`.
 *
 * One home for the spelling, because three things write it — a search
 * result's id, a resource listing and the template — and one thing reads it
 * back, {@see AgentDocuments}. The language is always present, so a URI is
 * unambiguous whatever the project's versioning scheme.
 */
final class McpUris
{
    /** The one template `resources/templates/list` returns. */
    public const string TEMPLATE = 'docup://{organisation}/{project}/{language}/{version}/{+path}';

    /** The URI of a path inside a version. */
    public static function of(string $organisation, string $project, SnapshotVersion $version, string $within): string
    {
        $path = implode('/', array_map('rawurlencode', explode('/', ltrim($within, '/'))));

        return 'docup://'.$organisation.'/'.$project.'/'.$version->language.'/'.$version->slug.'/'.$path;
    }
}
