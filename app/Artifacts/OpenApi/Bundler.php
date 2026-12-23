<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts\OpenApi;

use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\RejectionCode;

/**
 * §8.23.2: "Each reference is stored as one bundled JSON document beside its
 * sources." One document per reference, so the renderer in the reader's
 * browser fetches one same-origin URL and resolves nothing else.
 *
 * - A `$ref` into the root document stays a reference.
 * - A `$ref` to another file is inlined once. A schema goes under
 *   `components/schemas` (`definitions` in Swagger 2.0) by a collision-free
 *   name, because both renderers name a schema after its key there. Anything
 *   else is inlined where it was first referenced: a path item has no
 *   component section in OpenAPI 3.0, and guessing the section for the rest
 *   would be a way to be wrong.
 * - A root component that is itself a `$ref` to another file, the usual shape
 *   of a split document, is inlined in its own slot, so the schema keeps the
 *   name its author gave it.
 * - Every later `$ref` to the same target becomes a reference to where it was
 *   inlined. That is also what keeps a cycle a cycle: the target is recorded
 *   before it is walked, so walking back into it finds the record.
 *
 * 🛑 **Deterministic.** The walk follows document order, names are allocated
 * in that order, and nothing depends on a hash map's iteration or the clock.
 * The same files give the same bytes, which is what makes the bundle's digest
 * worth recording.
 *
 * 🛑 **Bounded.** Each target is inlined once, so the bundle is at most the
 * size of its sources plus the references between them, but overlapping
 * pointers into one file could still repeat a subtree. The walk counts nodes
 * and depth and refuses past {@see self::MAX_NODES} and {@see self::MAX_DEPTH},
 * which is what lets a worker's memory be measured against the largest
 * document the caps admit.
 */
final class Bundler
{
    /** Roughly six times the nodes of the largest real document measured, and well within a worker's memory. */
    public const int MAX_NODES = 2_000_000;

    /**
     * Eight times §8.23.2's per-document depth, counted along the walk rather
     * than in the output, so a chain of files each referencing the next is
     * bounded even where every link is lifted out to `components`.
     */
    public const int MAX_DEPTH = 1024;

    /** The component sections a root component may be inlined into, per major version. */
    private const array SECTIONS = [
        2 => [['definitions'], ['parameters'], ['responses'], ['securityDefinitions']],
        3 => [
            ['components', 'schemas'], ['components', 'responses'], ['components', 'parameters'],
            ['components', 'examples'], ['components', 'requestBodies'], ['components', 'headers'],
            ['components', 'securitySchemes'], ['components', 'links'], ['components', 'callbacks'],
            ['components', 'pathItems'],
        ],
    ];

    /** JSON Schema keywords whose value is one schema. */
    private const array SCHEMA_KEYWORDS = [
        'schema', 'items', 'additionalProperties', 'not', 'if', 'then', 'else', 'contains',
        'propertyNames', 'unevaluatedItems', 'unevaluatedProperties', 'additionalItems', 'contentSchema',
    ];

    /** JSON Schema keywords whose value maps names to schemas. */
    private const array SCHEMA_MAPS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];

    /** JSON Schema keywords whose value is a list of schemas. */
    private const array SCHEMA_LISTS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    /**
     * Keywords whose value is data, copied as it is, never followed.
     *
     * An API that accepts JSON Schema has `example: {"$ref": "https://…"}`,
     * which is a value, not a reference. Followed, it refused the whole
     * artifact as a remote reference, or put another file's contents in the
     * example (RM-790, B10-15).
     */
    private const array LITERAL_KEYWORDS = ['example', 'default', 'const', 'enum'];

    /**
     * Members whose keys are names an author chose, not keywords: a property
     * or a response called `default` is not the `default` keyword.
     */
    private const array NAMED_MAPS = [
        ...self::SCHEMA_MAPS, 'schemas', 'responses', 'parameters', 'examples', 'requestBodies', 'headers',
        'securitySchemes', 'links', 'callbacks', 'pathItems', 'paths', 'webhooks', 'content', 'encoding',
        'variables', 'mapping', 'scopes',
    ];

    /** @var array<string, string> target key => where it was inlined, as a pointer */
    private array $inlined = [];

    /** @var array<string, string> pointer of a root component slot => the target inlined there */
    private array $slots = [];

    /** @var array<string, mixed> schema name => bundled schema, in allocation order */
    private array $schemas = [];

    /** @var array<string, true> schema names in use */
    private array $names = [];

    /** @var array<string, int> the next suffix to try for each base name (RM-543) */
    private array $nextSuffix = [];

    private int $nodes = 0;

    /**
     * @param  OpenApiSources  $sources  every file under `openapi/`
     * @param  string  $root  the reference's own file, relative to `openapi/`
     * @param  int  $major  2 for Swagger 2.0, 3 for OpenAPI 3.x
     */
    private function __construct(
        private readonly OpenApiSources $sources,
        private readonly string $root,
        private readonly int $major,
    ) {}

    /**
     * Bundle one reference.
     *
     * @param  \stdClass  $document  the root file's tree, already parsed and versioned
     * @return \stdClass the bundled document
     *
     * @throws IngestRejected
     */
    public static function bundle(OpenApiSources $sources, string $root, \stdClass $document, int $major): \stdClass
    {
        $bundler = new self($sources, $root, $major);
        $bundler->reserveRootNames($document);
        $bundler->claimRootSlots($document);

        $bundled = $bundler->walk($document, $root, [], [], 0);

        if (! $bundled instanceof \stdClass) {
            throw IngestRejected::because(RejectionCode::OpenApiUnparseable, 'openapi/'.$root, 'the document root is not an object');
        }

        return $bundler->withSchemas($bundled);
    }

    /**
     * The schema names the root document already uses, so a bundled schema
     * never takes one.
     */
    private function reserveRootNames(\stdClass $document): void
    {
        try {
            $schemas = JsonPointer::get($document, $this->schemaSection());
        } catch (\OutOfBoundsException) {
            return;
        }

        if ($schemas instanceof \stdClass) {
            foreach (array_keys(get_object_vars($schemas)) as $name) {
                $this->names[(string) $name] = true;
            }
        }
    }

    /**
     * Root components that are only a `$ref` to another file: the target is
     * inlined into the slot, and every other `$ref` to it points there.
     *
     * @throws IngestRejected
     */
    private function claimRootSlots(\stdClass $document): void
    {
        foreach (self::SECTIONS[$this->major] as $section) {
            try {
                $components = JsonPointer::get($document, $section);
            } catch (\OutOfBoundsException) {
                continue;
            }

            if (! $components instanceof \stdClass) {
                continue;
            }

            foreach (get_object_vars($components) as $name => $component) {
                $ref = $component instanceof \stdClass ? ($component->{'$ref'} ?? null) : null;

                if (! is_string($ref)) {
                    continue;
                }

                $slot = [...$section, (string) $name];
                [$file, $tokens] = RefResolver::resolve($ref, $this->root, JsonPointer::encode($slot), $this->sources);

                if ($file === $this->root) {
                    continue;
                }

                $key = self::key($file, $tokens);
                $pointer = JsonPointer::encode($slot);

                $this->slots[$pointer] = $key;
                $this->inlined[$key] ??= $pointer;
            }
        }
    }

    /**
     * One node of the output.
     *
     * @param  string  $file  the file the node came from
     * @param  list<string>  $from  where the node is in that file
     * @param  list<string>  $to  where the node will be in the bundle
     *
     * @throws IngestRejected
     */
    private function walk(mixed $node, string $file, array $from, array $to, int $depth): mixed
    {
        if (++$this->nodes > self::MAX_NODES || $depth > self::MAX_DEPTH) {
            throw IngestRejected::because(
                RejectionCode::OpenApiBundleTooLarge,
                'openapi/'.$this->root,
                sprintf('more than %d nodes or %d levels', self::MAX_NODES, self::MAX_DEPTH),
            );
        }

        if (is_array($node)) {
            foreach ($node as $index => $item) {
                $walked = $this->walk($item, $file, [...$from, (string) $index], [...$to, (string) $index], $depth + 1);

                // Assigned only when it changed: an untouched list keeps
                // sharing its storage with the parsed tree.
                if ($walked !== $item) {
                    $node[$index] = $walked;
                }
            }

            return $node;
        }

        if (! $node instanceof \stdClass) {
            return $node;
        }

        $ref = $node->{'$ref'} ?? null;

        if (is_string($ref)) {
            return $this->reference($node, $ref, $file, $from, $to, $depth);
        }

        return $this->members($node, $file, $from, $to, $depth, inPlace: $file === $this->root);
    }

    /**
     * An object's members, each walked.
     *
     * 🛑 **The root document is bundled in place; every other file is
     * copied.** Measured on a 12 MiB document, the parsed tree is fourteen
     * times its size, and a copy doubled that. The root's own nodes are
     * reached exactly once — a `$ref` into the root stays a reference and is
     * never inlined — so rewriting them where they lie is safe. Another
     * file's nodes can be reached twice, through two pointers that overlap,
     * and a node already rewritten would be read the second time with its
     * references in the bundle's terms rather than its file's. So those are
     * copied, which leaves each source tree as it was parsed.
     *
     * @param  list<string>  $from
     * @param  list<string>  $to
     * @param  list<string>  $except  members to leave out
     * @param  bool  $inPlace  rewrite `$node` itself rather than a copy
     *
     * @throws IngestRejected
     */
    private function members(
        \stdClass $node,
        string $file,
        array $from,
        array $to,
        int $depth,
        array $except = [],
        bool $inPlace = false,
    ): \stdClass {
        $out = $inPlace ? $node : new \stdClass;

        foreach (get_object_vars($node) as $key => $value) {
            $key = (string) $key;

            if (in_array($key, $except, true)) {
                continue;
            }

            if (self::isLiteral($key, $value, $from)) {
                if (! $inPlace) {
                    $out->{$key} = $value;
                }

                continue;
            }

            $walked = $key === 'mapping' && end($from) === 'discriminator' && $value instanceof \stdClass
                ? $this->mapping($value, $file, [...$from, $key], [...$to, $key], $depth + 1)
                : $this->walk($value, $file, [...$from, $key], [...$to, $key], $depth + 1);

            if (! $inPlace || $walked !== $value) {
                $out->{$key} = $walked;
            }
        }

        return $out;
    }

    /**
     * Whether a member's value is data rather than part of the document.
     *
     * @param  list<string>  $from  where the member's object is in its file
     */
    private static function isLiteral(string $key, mixed $value, array $from): bool
    {
        $count = count($from);

        if (in_array($from[$count - 1] ?? '', self::NAMED_MAPS, true)) {
            return false;
        }

        // JSON Schema's `examples` is a list of values. OpenAPI's is a map of
        // Example Objects, whose `value` is the data.
        return in_array($key, self::LITERAL_KEYWORDS, true)
            || ($key === 'examples' && is_array($value))
            || ($key === 'value' && ($from[$count - 2] ?? '') === 'examples');
    }

    /**
     * A discriminator's mapping, each value that is a reference resolved.
     *
     * A value naming a file or a pointer was left as the author wrote it, so
     * after bundling it named a file that was not in the bundle and the
     * renderer could not choose the variant (RM-790, B10-14). Such a value
     * goes through the same resolver as a `$ref`, with the same refusals. A
     * bare name, such as `Dog`, is a schema's name and is kept.
     *
     * @param  list<string>  $from
     * @param  list<string>  $to
     *
     * @throws IngestRejected
     */
    private function mapping(\stdClass $mapping, string $file, array $from, array $to, int $depth): \stdClass
    {
        $out = new \stdClass;

        foreach (get_object_vars($mapping) as $name => $value) {
            $name = (string) $name;

            if (! is_string($value) || ! preg_match('~(?:[/#])|(?:\.(?:ya?ml|json)$)~i', $value)) {
                $out->{$name} = $value;

                continue;
            }

            $node = new \stdClass;
            $node->{'$ref'} = $value;
            $resolved = $this->reference($node, $value, $file, [...$from, $name], [...$to, $name], $depth + 1, asSchema: true);

            if (! $resolved instanceof \stdClass || ! is_string($resolved->{'$ref'} ?? null)) {
                throw IngestRejected::because(
                    RejectionCode::OpenApiRefUnsupported,
                    'openapi/'.$file,
                    'the discriminator mapping at '.JsonPointer::encode([...$from, $name]).' does not name a schema',
                );
            }

            $out->{$name} = $resolved->{'$ref'};
        }

        return $out;
    }

    /**
     * A `$ref`, resolved into the bundle.
     *
     * @param  list<string>  $from
     * @param  list<string>  $to
     * @param  bool  $asSchema  bundle the target as a schema wherever the reference sits
     *
     * @throws IngestRejected
     */
    private function reference(\stdClass $node, string $ref, string $file, array $from, array $to, int $depth, bool $asSchema = false): mixed
    {
        [$target, $tokens] = RefResolver::resolve($ref, $file, JsonPointer::encode($from), $this->sources);
        $here = JsonPointer::encode($to);

        // 3.1 lets a reference carry siblings (`description`, `summary`). Kept.
        $siblings = $this->members($node, $file, $from, $to, $depth, ['$ref']);

        if ($target === $this->root) {
            $this->resolveIn($target, $tokens, $file, $from);

            // Kept as the author wrote it when it was already local, so an
            // internal reference comes through byte for byte.
            return self::pointingAt($file === $this->root && str_starts_with($ref, '#') ? $ref : JsonPointer::fragment($tokens), $siblings);
        }

        $key = self::key($target, $tokens);

        if (($this->slots[$here] ?? null) === $key) {
            return self::merged($this->walk($this->resolveIn($target, $tokens, $file, $from), $target, $tokens, $to, $depth + 1), $siblings);
        }

        if (isset($this->inlined[$key])) {
            if ($this->inlined[$key] === $here) {
                throw IngestRejected::because(
                    RejectionCode::OpenApiRefUnsupported,
                    'openapi/'.$file,
                    '$ref at '.JsonPointer::encode($from).' resolves only to itself',
                );
            }

            return self::pointingAt('#'.self::fragmentOf($this->inlined[$key]), $siblings);
        }

        $value = $this->resolveIn($target, $tokens, $file, $from);

        if ($asSchema || $this->isSchema($to)) {
            $name = $this->allocate($target, $tokens);
            $section = [...$this->schemaSection(), $name];

            $this->inlined[$key] = JsonPointer::encode($section);
            $this->schemas[$name] = null;
            $this->schemas[$name] = $this->walk($value, $target, $tokens, $section, $depth + 1);

            return self::pointingAt(JsonPointer::fragment($section), $siblings);
        }

        $this->inlined[$key] = $here;

        return self::merged($this->walk($value, $target, $tokens, $to, $depth + 1), $siblings);
    }

    /**
     * The value a pointer names in a file.
     *
     * @param  list<string>  $tokens
     * @param  list<string>  $from  where the `$ref` was, for the refusal
     *
     * @throws IngestRejected
     */
    private function resolveIn(string $target, array $tokens, string $file, array $from): mixed
    {
        try {
            return JsonPointer::get($this->sources->tree($target), $tokens);
        } catch (\OutOfBoundsException) {
            throw IngestRejected::because(
                RejectionCode::OpenApiRefMissing,
                'openapi/'.$file,
                '$ref at '.JsonPointer::encode($from).' names '.JsonPointer::encode($tokens).' in openapi/'.$target.', which does not exist',
            );
        }
    }

    /**
     * Whether the node at this place in the bundle is a JSON Schema.
     *
     * Read from where it sits, which is the only thing that says: the same
     * file can be a schema in one document and an example in another.
     *
     * @param  list<string>  $to
     */
    private function isSchema(array $to): bool
    {
        $count = count($to);
        $last = $to[$count - 1] ?? '';
        $parent = $to[$count - 2] ?? '';

        if ($count === count($this->schemaSection()) + 1 && array_slice($to, 0, -1) === $this->schemaSection()) {
            return true;
        }

        return in_array($last, self::SCHEMA_KEYWORDS, true)
            || in_array($parent, self::SCHEMA_MAPS, true)
            || (in_array($parent, self::SCHEMA_LISTS, true) && ctype_digit($last));
    }

    /**
     * A name for a bundled schema: the pointer's last token, or the file's
     * name, made a legal component key and numbered past any name in use.
     *
     * @param  list<string>  $tokens
     */
    private function allocate(string $file, array $tokens): string
    {
        $base = $tokens === [] ? pathinfo($file, PATHINFO_FILENAME) : $tokens[count($tokens) - 1];

        // OpenAPI's component key grammar, ^[a-zA-Z0-9.\-_]+$.
        $base = substr(trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $base), '_'), 0, 64);
        $base = $base === '' ? 'Schema' : $base;

        $name = $base;

        // RM-543: from the base's last suffix, as OperationIndex does.
        $this->nextSuffix[$base] ??= 2;

        while (isset($this->names[$name])) {
            $name = $base.'-'.$this->nextSuffix[$base]++;
        }

        $this->names[$name] = true;

        return $name;
    }

    /**
     * The bundled schemas, added under the root's schema section in the order
     * they were allocated.
     *
     * @throws IngestRejected
     */
    private function withSchemas(\stdClass $document): \stdClass
    {
        if ($this->schemas === []) {
            return $document;
        }

        $node = $document;

        foreach ($this->schemaSection() as $segment) {
            $node->{$segment} ??= new \stdClass;
            $node = $node->{$segment};

            if (! $node instanceof \stdClass) {
                throw IngestRejected::because(
                    RejectionCode::OpenApiUnparseable,
                    'openapi/'.$this->root,
                    JsonPointer::encode($this->schemaSection()).' is not an object',
                );
            }
        }

        foreach ($this->schemas as $name => $schema) {
            $node->{$name} = $schema;
        }

        return $document;
    }

    /** @return list<string> */
    private function schemaSection(): array
    {
        return $this->major === 2 ? ['definitions'] : ['components', 'schemas'];
    }

    /** @param  list<string>  $tokens */
    private static function key(string $file, array $tokens): string
    {
        return $file.'#'.JsonPointer::encode($tokens);
    }

    /** A pointer as a percent-encoded fragment body, without its `#`. */
    private static function fragmentOf(string $pointer): string
    {
        return substr(JsonPointer::fragment(JsonPointer::parse($pointer)), 1);
    }

    /** A reference object: `$ref` first, then its siblings. */
    private static function pointingAt(string $ref, \stdClass $siblings): \stdClass
    {
        $out = new \stdClass;
        $out->{'$ref'} = $ref;

        foreach (get_object_vars($siblings) as $key => $value) {
            $out->{(string) $key} = $value;
        }

        return $out;
    }

    /** The inlined value with a reference's siblings over it, as 3.1 reads them. */
    private static function merged(mixed $value, \stdClass $siblings): mixed
    {
        if (! $value instanceof \stdClass || get_object_vars($siblings) === []) {
            return $value;
        }

        $out = clone $value;

        foreach (get_object_vars($siblings) as $key => $sibling) {
            $out->{(string) $key} = $sibling;
        }

        return $out;
    }
}
