<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Knowledge;

use App\Artifacts\OpenApi\JsonPointer;
use App\Artifacts\OpenApi\OperationIndex;

/**
 * §8.24.9: "OpenAPI operations (§8.23.9) are knowledge sections, rendered from
 * the bundled document."
 *
 * A rendered reference holds no text until a script runs, so an agent reads
 * the operation from the document itself: its method and path, summary and
 * description, a parameters table, the request body and the responses. The
 * description is the author's own CommonMark (the OpenAPI specification says
 * so) and is kept as written.
 *
 * 🛑 Every string is cleaned and counted here, into the section's tally. The
 * search text holds a subset of these strings (names, summary, description),
 * which is why the search side strips without counting: the count is the
 * Markdown's, once.
 *
 * Bounded: a reference is under §8.23.2's memory budget already, and each
 * table here is cut at {@see self::MAX_ROWS} rows with a note, so one
 * operation with ten thousand parameters cannot fill a page's 256 KiB.
 */
final readonly class OpenApiMarkdown
{
    /** The most rows in one table. */
    private const int MAX_ROWS = 200;

    /** @param  \stdClass  $document  the bundled document, as §8.23.9 reads it */
    public function __construct(private \stdClass $document) {}

    /**
     * One operation's section.
     *
     * @param  array{method: string, path: string, operation_id: string|null, tags: list<string>}  $operation  from {@see OperationIndex}
     * @param  RemovedCodePoints  $removed  counted into, for the section
     */
    public function operation(array $operation, RemovedCodePoints $removed): string
    {
        $paths = $this->document->paths ?? null;
        $item = $paths instanceof \stdClass ? $this->local($paths->{$operation['path']} ?? null) : null;
        $node = $item instanceof \stdClass ? $this->local($item->{$operation['method']} ?? null) : null;

        if (! $item instanceof \stdClass || ! $node instanceof \stdClass) {
            return '';
        }

        $clean = static fn (string $text): string => InvisibleCodePoints::clean($text, $removed);
        $blocks = ['## '.strtoupper($operation['method']).' '.$clean($operation['path'])];

        foreach (['summary', 'description'] as $field) {
            $value = $node->{$field} ?? null;

            if (is_string($value) && trim($value) !== '') {
                $blocks[] = trim($clean($value));
            }
        }

        $facts = [];

        if ($operation['operation_id'] !== null) {
            $facts[] = 'Operation ID: `'.$clean($operation['operation_id']).'`';
        }

        if ($operation['tags'] !== []) {
            $facts[] = 'Tags: '.$clean(implode(', ', $operation['tags']));
        }

        if (($node->deprecated ?? false) === true) {
            $facts[] = 'Deprecated.';
        }

        if ($facts !== []) {
            $blocks[] = implode("\n", $facts);
        }

        $parameters = $this->parameters([...$this->list($item->parameters ?? null), ...$this->list($node->parameters ?? null)], $clean);

        if ($parameters !== '') {
            $blocks[] = "### Parameters\n\n".$parameters;
        }

        $body = $this->requestBody($node, $clean);

        if ($body !== '') {
            $blocks[] = "### Request body\n\n".$body;
        }

        $responses = $this->responses($node->responses ?? null, $clean);

        if ($responses !== '') {
            $blocks[] = "### Responses\n\n".$responses;
        }

        return implode("\n\n", $blocks);
    }

    /**
     * A tag's section: its name and its description.
     *
     * @param  RemovedCodePoints  $removed  counted into, for the section
     */
    public function tag(string $name, string $description, RemovedCodePoints $removed): string
    {
        return '## '.InvisibleCodePoints::clean($name, $removed)."\n\n".trim(InvisibleCodePoints::clean($description, $removed));
    }

    /**
     * The parameters table; a Swagger 2.0 `body` parameter is the request
     * body's, and left to {@see self::requestBody()}.
     *
     * @param  list<mixed>  $parameters
     * @param  \Closure(string): string  $clean
     */
    private function parameters(array $parameters, \Closure $clean): string
    {
        $rows = [];

        foreach ($parameters as $parameter) {
            $parameter = $this->local($parameter);

            if (! $parameter instanceof \stdClass || ! is_string($parameter->name ?? null) || ($parameter->in ?? null) === 'body') {
                continue;
            }

            $rows[] = [
                '`'.$clean($parameter->name).'`',
                $clean(is_string($parameter->in ?? null) ? $parameter->in : ''),
                ($parameter->required ?? false) === true ? 'yes' : 'no',
                $clean($this->type($parameter->schema ?? $parameter)),
                $clean(is_string($parameter->description ?? null) ? $parameter->description : ''),
            ];
        }

        return $this->table(['Name', 'In', 'Required', 'Type', 'Description'], $rows);
    }

    /**
     * The request body: each media type with its schema's top-level
     * properties, or a Swagger 2.0 `body` parameter's.
     *
     * @param  \Closure(string): string  $clean
     */
    private function requestBody(\stdClass $operation, \Closure $clean): string
    {
        $body = $this->local($operation->requestBody ?? null);
        $schemas = [];
        $required = false;
        $description = '';

        if ($body instanceof \stdClass) {
            $required = ($body->required ?? false) === true;
            $description = is_string($body->description ?? null) ? $body->description : '';

            foreach (get_object_vars($body->content ?? new \stdClass) as $media => $content) {
                $schemas[(string) $media] = $content instanceof \stdClass ? ($content->schema ?? null) : null;
            }
        }

        foreach ($this->list($operation->parameters ?? null) as $parameter) {
            $parameter = $this->local($parameter);

            if ($parameter instanceof \stdClass && ($parameter->in ?? null) === 'body') {
                $required = ($parameter->required ?? false) === true;
                $description = is_string($parameter->description ?? null) ? $parameter->description : $description;
                $schemas['body'] = $parameter->schema ?? null;
            }
        }

        if ($schemas === []) {
            return '';
        }

        $out = [];

        if (trim($description) !== '') {
            $out[] = trim($clean($description));
        }

        foreach ($schemas as $media => $schema) {
            $line = ($media === 'body' ? 'Body' : '`'.$clean($media).'`').($required ? ' (required)' : '').': '.$clean($this->type($schema));
            $out[] = $line;

            $resolved = $this->local($schema);
            $properties = $resolved instanceof \stdClass ? ($resolved->properties ?? null) : null;
            $mandatory = $resolved instanceof \stdClass && is_array($resolved->required ?? null) ? $resolved->required : [];
            $rows = [];

            foreach ($properties instanceof \stdClass ? get_object_vars($properties) : [] as $name => $property) {
                $property = $this->local($property);
                $rows[] = [
                    '`'.$clean((string) $name).'`',
                    $clean($this->type($property)),
                    in_array($name, $mandatory, true) ? 'yes' : 'no',
                    $clean($property instanceof \stdClass && is_string($property->description ?? null) ? $property->description : ''),
                ];
            }

            $table = $this->table(['Property', 'Type', 'Required', 'Description'], $rows);

            if ($table !== '') {
                $out[] = $table;
            }
        }

        return implode("\n\n", $out);
    }

    /**
     * The responses table: status and description.
     *
     * @param  \Closure(string): string  $clean
     */
    private function responses(mixed $responses, \Closure $clean): string
    {
        $rows = [];

        foreach ($responses instanceof \stdClass ? get_object_vars($responses) : [] as $status => $response) {
            $response = $this->local($response);
            $rows[] = [
                '`'.$clean((string) $status).'`',
                $clean($response instanceof \stdClass && is_string($response->description ?? null) ? $response->description : ''),
            ];
        }

        return $this->table(['Status', 'Description'], $rows);
    }

    /**
     * A schema's type in a few words: `string`, `array of Pet`, or the name
     * a `$ref` gives it.
     */
    private function type(mixed $schema, int $depth = 0): string
    {
        if (! $schema instanceof \stdClass || $depth > 3) {
            return '';
        }

        $ref = $schema->{'$ref'} ?? null;

        if (is_string($ref)) {
            $name = substr((string) strrchr('/'.$ref, '/'), 1);

            return rawurldecode(str_replace(['~1', '~0'], ['/', '~'], $name));
        }

        $type = $schema->type ?? null;
        $type = is_array($type) ? implode(' or ', array_filter($type, 'is_string')) : (is_string($type) ? $type : '');

        if ($type === 'array') {
            $items = $this->type($schema->items ?? null, $depth + 1);

            return $items === '' ? 'array' : 'array of '.$items;
        }

        $format = is_string($schema->format ?? null) ? ' ('.$schema->format.')' : '';

        return $type.$format;
    }

    /**
     * A GFM table, cut at {@see self::MAX_ROWS} rows with a note.
     *
     * @param  list<string>  $header
     * @param  list<list<string>>  $rows
     */
    private function table(array $header, array $rows): string
    {
        if ($rows === []) {
            return '';
        }

        $cell = static fn (string $text): string => str_replace('|', '\|', trim((string) preg_replace('/\s+/', ' ', $text)));
        $line = static fn (array $cells): string => '| '.implode(' | ', array_map($cell, $cells)).' |';
        $out = [$line($header), '|'.str_repeat(' --- |', count($header))];

        foreach (array_slice($rows, 0, self::MAX_ROWS) as $row) {
            $out[] = $line($row);
        }

        $table = implode("\n", $out);

        return count($rows) > self::MAX_ROWS
            ? $table."\n\n*".(count($rows) - self::MAX_ROWS).' more rows are in the reference itself.*'
            : $table;
    }

    /**
     * A list, or an empty one.
     *
     * @return list<mixed>
     */
    private function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /** A node, or what its local `$ref` names, one step only, as the operation index reads it. */
    private function local(mixed $node): mixed
    {
        $ref = $node instanceof \stdClass ? ($node->{'$ref'} ?? null) : null;

        if (! is_string($ref) || ! str_starts_with($ref, '#')) {
            return $node;
        }

        try {
            return JsonPointer::get($this->document, JsonPointer::parse(rawurldecode(substr($ref, 1))));
        } catch (\InvalidArgumentException|\OutOfBoundsException) {
            return null;
        }
    }
}
