<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts\OpenApi;

/**
 * The operations and tags of a bundled document, each with its
 * renderer-independent address (§8.23.8).
 *
 * > "Every operation MUST have a renderer-independent address,
 * > `#op/<operationId>`, or `#op/<method>-<path>` slugified when it has no
 * > `operationId`. The loader translates it into the active renderer's own
 * > deep link. Search, the knowledge base (§8.24) and cross-references use it,
 * > so switching renderer breaks no link."
 *
 * 🛑 **One algorithm, two implementations.** The reference loader computes
 * the same addresses in the reader's browser from the same document
 * (`resources/js/openapi/addresses.js`), and both are held to the vectors in
 * `tests/Fixtures/openapi/addresses.json`. A change here that is not made
 * there breaks every search result's landing place, silently, so the vectors
 * are the contract and neither implementation is.
 *
 * - Operations are taken in document order: paths as written, then each
 *   path item's methods as written.
 * - An address is `op/` and the `operationId` as written. It becomes a URL
 *   fragment only through {@see self::fragment()}, which percent-encodes it
 *   and keeps `/`; encoding it here as well would encode it twice.
 * - Without one, the method and the path, lower-cased, with every run of
 *   anything but `a-z0-9` made one hyphen.
 * - A second operation with the same address gets `-2`, then `-3`.
 */
final class OperationIndex
{
    /** The methods a path item holds operations under; `query` is OpenAPI 3.2's. */
    public const array METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace', 'query'];

    /** Past this many operations, a reference's nav lists its tags alone. */
    public const int MAX_NAV_OPERATIONS = 500;

    /**
     * @param  list<array{address: string, method: string, path: string, operation_id: string|null, summary: string, description: string, tags: list<string>, parameters: list<string>, properties: list<string>}>  $operations
     * @param  list<array{name: string, address: string, description: string}>  $tags
     */
    private function __construct(
        public readonly array $operations,
        public readonly array $tags,
    ) {}

    /** Index a bundled document. */
    public static function of(\stdClass $document): self
    {
        $operations = [];
        $seen = [];
        $next = [];
        $paths = $document->paths ?? null;

        foreach ($paths instanceof \stdClass ? get_object_vars($paths) : [] as $path => $item) {
            $path = (string) $path;
            $item = self::local($document, $item);

            if (! $item instanceof \stdClass) {
                continue;
            }

            $shared = self::parameterNames($document, $item->parameters ?? null);

            foreach (get_object_vars($item) as $method => $operation) {
                $method = (string) $method;

                if (! in_array($method, self::METHODS, true) || ! $operation instanceof \stdClass) {
                    continue;
                }

                $id = is_string($operation->operationId ?? null) && $operation->operationId !== '' ? $operation->operationId : null;
                $base = 'op/'.($id ?? $method.'-'.self::slug($path));
                $address = $base;

                /*
                 * RM-543: from the base's last suffix, not from 2 again, so
                 * ten thousand operations sharing an id cost ten thousand
                 * steps, not fifty million. Every suffix below it is taken, so
                 * the addresses are the same ones (addresses.json, loader.js).
                 */
                $next[$base] ??= 2;

                while (isset($seen[$address])) {
                    $address = $base.'-'.$next[$base]++;
                }

                $seen[$address] = true;

                $operations[] = [
                    'address' => $address,
                    'method' => $method,
                    'path' => $path,
                    'operation_id' => $id,
                    'summary' => self::text($operation->summary ?? null),
                    'description' => self::text($operation->description ?? null),
                    'tags' => self::strings($operation->tags ?? null),
                    'parameters' => array_values(array_unique([...$shared, ...self::parameterNames($document, $operation->parameters ?? null)])),
                    'properties' => self::bodyProperties($document, $operation),
                ];
            }
        }

        return new self($operations, self::tags($document, $operations));
    }

    /**
     * §8.23.10's nav fragment: "tags, then operations by summary", under one
     * node for the reference, in the loose shape `NavFragment::normalise()`
     * reads.
     *
     * An operation with no summary is labelled by method and path, and one
     * with no tag sits directly under the reference. 🛑 Bounded: past
     * {@see self::MAX_NAV_OPERATIONS} operations the fragment lists the tags
     * alone, because §8.7.6's fragment holds 2,000 nodes for the whole
     * component and a large API would otherwise crowd out the guide beside it.
     *
     * @param  string  $name  the reference's name, for the hrefs
     * @param  string  $title  its title, for the top node
     * @return list<array{label: string, href: string, children?: list<array<string, mixed>>}>
     */
    public function nav(string $name, string $title): array
    {
        $base = 'openapi/'.$name.'/';
        $withOperations = count($this->operations) <= self::MAX_NAV_OPERATIONS;
        $byTag = [];
        $untagged = [];

        foreach ($withOperations ? $this->operations : [] as $operation) {
            $node = [
                'label' => $operation['summary'] !== '' ? $operation['summary'] : strtoupper($operation['method']).' '.$operation['path'],
                'href' => $base.'#'.self::fragment($operation['address']),
            ];

            if ($operation['tags'] === []) {
                $untagged[] = $node;

                continue;
            }

            // An operation appears under its first tag only, so a sidebar does
            // not list it twice.
            $byTag[$operation['tags'][0]][] = $node;
        }

        $children = [];

        foreach ($this->tags as $tag) {
            if ($withOperations && ! isset($byTag[$tag['name']])) {
                continue;
            }

            $children[] = ['label' => $tag['name'], 'href' => $base.'#'.self::fragment($tag['address']), 'children' => $byTag[$tag['name']] ?? []];
        }

        return [['label' => $title, 'href' => $base, 'children' => [...$children, ...$untagged]]];
    }

    /** A tag's address: `tag/` and the tag's name as written. */
    public static function tagAddress(string $name): string
    {
        return 'tag/'.$name;
    }

    /**
     * An address as a URL fragment, without the `#`: percent-encoded as
     * `rawurlencode()` does, with `/` kept, which RFC 3986 allows in a
     * fragment. Search builds its links the same way (`SearchUrls`).
     */
    public static function fragment(string $address): string
    {
        return str_replace('%2F', '/', rawurlencode($address));
    }

    /** §8.23.8's slug: lower case, every run of anything but `a-z0-9` one hyphen. */
    public static function slug(string $path): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($path)), '-');

        return $slug === '' ? 'root' : $slug;
    }

    /**
     * The document's tags: those it declares, in its order, then any an
     * operation names that it does not.
     *
     * @param  list<array{tags: list<string>}>  $operations
     * @return list<array{name: string, address: string, description: string}>
     */
    private static function tags(\stdClass $document, array $operations): array
    {
        $tags = [];

        foreach (is_array($document->tags ?? null) ? $document->tags : [] as $tag) {
            if ($tag instanceof \stdClass && is_string($tag->name ?? null) && $tag->name !== '') {
                $tags[$tag->name] ??= self::text($tag->description ?? null);
            }
        }

        foreach ($operations as $operation) {
            foreach ($operation['tags'] as $name) {
                $tags[$name] ??= '';
            }
        }

        $list = [];

        foreach ($tags as $name => $description) {
            $list[] = ['name' => (string) $name, 'address' => self::tagAddress((string) $name), 'description' => $description];
        }

        return $list;
    }

    /**
     * Parameter names, following a local `$ref` once.
     *
     * @return list<string>
     */
    private static function parameterNames(\stdClass $document, mixed $parameters): array
    {
        $names = [];

        foreach (is_array($parameters) ? $parameters : [] as $parameter) {
            $parameter = self::local($document, $parameter);

            if ($parameter instanceof \stdClass && is_string($parameter->name ?? null) && ($parameter->in ?? null) !== 'body') {
                $names[] = $parameter->name;
            }

            // Swagger 2.0's body parameter carries its schema here.
            if ($parameter instanceof \stdClass && ($parameter->in ?? null) === 'body') {
                $names = [...$names, ...self::schemaProperties($document, $parameter->schema ?? null)];
            }
        }

        return $names;
    }

    /**
     * A request body's top-level property names, for every media type.
     *
     * @return list<string>
     */
    private static function bodyProperties(\stdClass $document, \stdClass $operation): array
    {
        $body = self::local($document, $operation->requestBody ?? null);
        $content = $body instanceof \stdClass ? ($body->content ?? null) : null;
        $names = [];

        foreach ($content instanceof \stdClass ? get_object_vars($content) : [] as $media) {
            if ($media instanceof \stdClass) {
                $names = [...$names, ...self::schemaProperties($document, $media->schema ?? null)];
            }
        }

        return array_values(array_unique($names));
    }

    /** @return list<string> */
    private static function schemaProperties(\stdClass $document, mixed $schema): array
    {
        $schema = self::local($document, $schema);
        $properties = $schema instanceof \stdClass ? ($schema->properties ?? null) : null;

        return $properties instanceof \stdClass ? array_map('strval', array_keys(get_object_vars($properties))) : [];
    }

    /** A node, or what its local `$ref` names, one step only: an index, not a resolver. */
    private static function local(\stdClass $document, mixed $node): mixed
    {
        $ref = $node instanceof \stdClass ? ($node->{'$ref'} ?? null) : null;

        if (! is_string($ref) || ! str_starts_with($ref, '#')) {
            return $node;
        }

        try {
            return JsonPointer::get($document, JsonPointer::parse(rawurldecode(substr($ref, 1))));
        } catch (\InvalidArgumentException|\OutOfBoundsException) {
            return null;
        }
    }

    /** Text an author wrote, Markdown and markup removed, on one line. */
    private static function text(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $plain = strip_tags($value);
        $plain = (string) preg_replace('/[`*_#>\[\]]+/', ' ', $plain);

        return trim((string) preg_replace('/\s+/u', ' ', $plain));
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && $item !== '')) : [];
    }
}
