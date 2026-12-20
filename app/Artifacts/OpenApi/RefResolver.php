<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts\OpenApi;

use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\RejectionCode;

/**
 * 🛑 §8.23.2's rule for `$ref`, and the only place a `$ref` string is read.
 *
 * > "A `$ref` MUST resolve to a JSON pointer in the same document or to a
 * > relative path inside `openapi/`. An absolute URI, an absolute path, a `..`
 * > that leaves the directory or a symbolic link MUST be refused, and ingest
 * > MUST make no network request."
 *
 * The answer is a file under `openapi/` that the artifact holds, and a JSON
 * pointer. Nothing else is ever returned, so the bundler has nowhere to go
 * but another key of {@see OpenApiSources}. A symbolic link never reaches
 * here: the ingestor refuses every link before it reads a byte.
 *
 * 🛑 The scheme test comes first and is RFC 3986's: anything that begins
 * `letters:` is a URI with a scheme, so `https:`, `file:`, `urn:`, `data:`
 * and a Windows drive letter are all one refusal, and `//host/x`, a
 * network-path reference, is another way of naming a host. Listing schemes
 * instead would miss the one nobody listed.
 */
final class RefResolver
{
    /** The extensions a `$ref` may name: the formats {@see OpenApiSources} parses. */
    private const array DOCUMENT_EXTENSIONS = ['json', 'yaml', 'yml'];

    /**
     * Resolve a `$ref` found in one file.
     *
     * @param  string  $ref  the `$ref` value, as the author wrote it
     * @param  string  $file  the file it was found in, relative to `openapi/`
     * @param  string  $at  the JSON pointer it was found at, for the refusal
     * @return array{0: string, 1: list<string>} the target file, relative to
     *                                           `openapi/`, and the pointer's tokens
     *
     * @throws IngestRejected
     */
    public static function resolve(string $ref, string $file, string $at, OpenApiSources $sources): array
    {
        $entry = 'openapi/'.$file;
        $where = $at === '' ? '$ref at the document root' : '$ref at '.$at;

        if (preg_match('/[\x00-\x1F\x7F]/', $ref) === 1) {
            throw IngestRejected::because(RejectionCode::OpenApiRefUnsupported, $entry, $where.' contains a control character');
        }

        if (preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*:#', $ref) === 1 || str_starts_with($ref, '//')) {
            throw IngestRejected::because(RejectionCode::OpenApiRefRemote, $entry, $where.' names another host or scheme');
        }

        // A backslash means a different path to different readers, as in archive names.
        if (str_contains($ref, '\\')) {
            throw IngestRejected::because(RejectionCode::OpenApiRefEscape, $entry, $where.' contains a backslash');
        }

        $hash = strpos($ref, '#');
        $path = $hash === false ? $ref : substr($ref, 0, $hash);
        $fragment = $hash === false ? '' : rawurldecode(substr($ref, $hash + 1));

        if (str_contains($path, '?')) {
            throw IngestRejected::because(RejectionCode::OpenApiRefUnsupported, $entry, $where.' has a query string');
        }

        if ($fragment !== '' && ! str_starts_with($fragment, '/')) {
            throw IngestRejected::because(
                RejectionCode::OpenApiRefUnsupported,
                $entry,
                $where.' has a fragment that is not a JSON pointer',
            );
        }

        $target = $path === '' ? $file : self::relative(rawurldecode($path), $file, $entry, $where);

        if (! $sources->has($target)) {
            throw IngestRejected::because(RejectionCode::OpenApiRefMissing, $entry, $where.' names openapi/'.$target.', which the artifact does not hold');
        }

        if (! in_array(strtolower(pathinfo($target, PATHINFO_EXTENSION)), self::DOCUMENT_EXTENSIONS, true)) {
            throw IngestRejected::because(RejectionCode::OpenApiRefUnsupported, $entry, $where.' names a file that is not JSON or YAML');
        }

        return [$target, JsonPointer::parse($fragment)];
    }

    /**
     * A relative path, resolved against the referring file's directory.
     *
     * Resolved rather than refused when it holds `.` or `..`, unlike an
     * archive's entry names: `../common/error.yaml` is how split documents
     * are written. What is refused is leaving `openapi/`.
     *
     * @throws IngestRejected
     */
    private static function relative(string $path, string $file, string $entry, string $where): string
    {
        if (str_starts_with($path, '/')) {
            throw IngestRejected::because(RejectionCode::OpenApiRefEscape, $entry, $where.' is an absolute path');
        }

        $segments = explode('/', $file);
        array_pop($segments);

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($segments === []) {
                    throw IngestRejected::because(RejectionCode::OpenApiRefEscape, $entry, $where.' leaves openapi/');
                }

                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return implode('/', $segments);
    }
}
