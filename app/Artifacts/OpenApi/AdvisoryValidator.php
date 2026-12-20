<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts\OpenApi;

use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;

/**
 * §8.23.2's advisory check: a bundled document against the OpenAPI
 * Initiative's JSON Schema for its version.
 *
 * > "Validation against the OpenAPI Initiative's JSON Schema for the
 * > document's version is **advisory**: findings go to the ingest report and
 * > the build log and never block publishing, because both renderers render
 * > documents that fail it."
 *
 * 🛑 **It never throws.** A finding, a validator that cannot run and a
 * document too large to check all come back as text, so nothing here can turn
 * an advisory check into a refusal.
 *
 * The schemas are vendored under `resources/openapi/schemas/`, from
 * `spec.openapis.org`, and registered by their own `$id`, so the validator
 * resolves them from disk and has no way to fetch anything. Only 3.1 and 3.2
 * are checked: their schemas are JSON Schema 2020-12, which
 * `opis/json-schema` implements. Swagger 2.0's and OpenAPI 3.0's are draft 4,
 * which it does not, and a check run under the wrong draft would report
 * findings that are not there; those documents are reported as unchecked
 * instead.
 *
 * 🛑 `CompliantValidator`, not opis's default `Validator`: the default inserts
 * a schema's `default` values into the data it checks, measured on the
 * petstore fixture as `explode` and `allowReserved` appearing on parameters
 * and then reported as unevaluated properties. The compliant one runs JSON
 * Schema and none of opis's extensions. The document is decoded afresh from
 * the stored bytes too, so nothing the check does can reach them.
 */
final class AdvisoryValidator
{
    /** At most this many findings per document; past it the log says how many more. */
    public const int MAX_FINDINGS = 20;

    /**
     * Past this, a document is not checked. Validation walks the whole
     * document for every applicable subschema, so its cost grows faster than
     * the document; the caps bound parsing, and this bounds the check.
     */
    public const int MAX_BYTES = 4 * 1024 * 1024;

    /** Version prefix => the schema's `$id`, which is also its file name's stem. */
    private const array SCHEMAS = [
        '3.1' => 'https://spec.openapis.org/oas/3.1/schema/2022-10-07',
        '3.2' => 'https://spec.openapis.org/oas/3.2/schema/2025-09-17',
    ];

    /**
     * Findings for one bundled document.
     *
     * @param  string  $bundle  the bundled document's JSON, as it is stored
     * @param  string  $version  the document's `openapi` or `swagger` value
     * @return list<string> empty when the document passes
     */
    public function findings(string $bundle, string $version): array
    {
        $schema = self::SCHEMAS[substr($version, 0, 3)] ?? null;

        if ($schema === null) {
            return ["Not checked: DocUp checks OpenAPI 3.1 and 3.2 documents against the OpenAPI schema, and this is {$version}."];
        }

        if (strlen($bundle) > self::MAX_BYTES) {
            return ['Not checked: the document is larger than '.self::MAX_BYTES.' bytes.'];
        }

        try {
            return $this->validate(json_decode($bundle, false, Bundler::MAX_DEPTH + 8, JSON_THROW_ON_ERROR), $schema);
        } catch (\Throwable $throwable) {
            return ['Not checked: the OpenAPI schema check could not run ('.$throwable::class.').'];
        }
    }

    /** @return list<string> */
    private function validate(mixed $document, string $schema): array
    {
        $validator = new CompliantValidator(max_errors: self::MAX_FINDINGS, stop_at_first_error: false);

        foreach (self::SCHEMAS as $id) {
            $validator->resolver()?->registerRaw(self::schema($id), $id);
        }

        $error = $validator->validate($document, $schema)->error();

        if ($error === null) {
            return [];
        }

        $findings = [];

        foreach ((new ErrorFormatter)->format($error, true) as $pointer => $messages) {
            foreach ((array) $messages as $message) {
                $findings[] = ($pointer === '' ? '/' : $pointer).': '.mb_strimwidth((string) $message, 0, 300, '…');
            }
        }

        return array_slice($findings, 0, self::MAX_FINDINGS);
    }

    /**
     * The vendored copy of a schema, with its dynamic references made static.
     *
     * 🛑 Measured: `opis/json-schema` 2.4 resolves `"$dynamicRef": "#meta"`
     * to the root of the OpenAPI schema rather than to `$defs/schema`, which
     * is where `$dynamicAnchor: meta` is, so every Schema Object was reported
     * as an OpenAPI document missing `openapi` and `info`. With no dialect
     * extending the base schema, the dynamic reference can only resolve to
     * `$defs/schema`, so the static `$ref` is the same rule. The file on disk
     * stays byte for byte the upstream one; the substitution is made here.
     */
    private static function schema(string $id): string
    {
        $parts = explode('/', $id);
        $schema = (string) file_get_contents(resource_path('openapi/schemas/oas-'.$parts[4].'-'.$parts[6].'.json'));

        return str_replace('"$dynamicRef": "#meta"', '"$ref": "#/$defs/schema"', $schema);
    }
}
