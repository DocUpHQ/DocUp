<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Api\OpenApi;
use App\Api\RequestFields;
use App\Api\Schema;
use Tests\Support\ApiRequestRules;
use Tests\TestCase;

/**
 * 🛑 RM-831 (§8.19.1): the OpenAPI document declares what each route takes.
 *
 * It listed paths, capabilities and responses, and no request body or query
 * parameter, so a generated client had no argument for a body and filters
 * such as `owner`, `after` or `limit` were invisible. {@see RequestFields} is
 * the declaration, and this holds it to each controller's own validation
 * rules: change a rule and not the declaration, and this fails.
 *
 * To regenerate the declaration after changing a rule:
 *
 *     DOCUP_WRITE_REQUEST_FIELDS=1 ./vendor/bin/pest tests/Feature/Api/OpenApiRequestsTest.php
 *
 * then run Pint on `app/Api/RequestFields.php` and read the diff.
 */
final class OpenApiRequestsTest extends TestCase
{
    public function test_the_declaration_is_what_each_action_validates(): void
    {
        $extracted = (new ApiRequestRules)->all();

        if (getenv('DOCUP_WRITE_REQUEST_FIELDS') === '1') {
            file_put_contents(app_path('Api/RequestFields.php'), self::source($extracted));
            // Written, and failed rather than skipped: a skip would count against §9.4's ceiling, and this run checked nothing.
            $this->fail('app/Api/RequestFields.php written: run Pint on it, read the diff, and run this test again without the variable.');
        }

        $this->assertSame($extracted, RequestFields::FIELDS, 'a validation rule changed and the declaration did not: regenerate it (see this class\'s docblock)');
    }

    /**
     * 🛑 A route that changes something takes a body, or says why it takes
     * none. A new write route with neither fails here.
     */
    public function test_every_write_route_declares_its_body_or_why_it_has_none(): void
    {
        $undeclared = [];

        foreach (OpenApi::routes() as $route) {
            $name = (string) $route->getName();

            if (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH']) === []) {
                continue;
            }

            if (! isset(RequestFields::FIELDS[$name]) && ! isset(Schema::NO_REQUEST_BODY[$name])) {
                $undeclared[] = $name;
            }
        }

        $this->assertSame([], $undeclared, 'these routes change something and neither declare a body nor say why they take none');

        foreach (array_keys(Schema::NO_REQUEST_BODY) as $name) {
            $this->assertArrayNotHasKey($name, RequestFields::FIELDS, $name.' takes a body, so it needs no reason for taking none');
        }
    }

    /** The declaration is what the document publishes: a body for a write, query parameters for a read. */
    public function test_the_document_publishes_bodies_and_query_parameters(): void
    {
        $paths = OpenApi::document()['paths'];

        $update = $paths['/projects/{project}']['patch'];
        $schema = $update['requestBody']['content']['application/json']['schema'];
        $this->assertSame('boolean', $schema['properties']['fork_builds_enabled']['type']);
        $this->assertSame(['string', 'null'], $schema['properties']['description']['type'], 'nullable is a type in OpenAPI 3.1');
        $this->assertArrayNotHasKey('required', $schema, 'every project field is optional on an update');

        $create = $paths['/projects']['post']['requestBody'];
        $this->assertTrue($create['required']);
        $this->assertSame(['name', 'slug'], $create['content']['application/json']['schema']['required']);
        $this->assertSame(['public', 'authenticated', 'members', 'restricted'], $create['content']['application/json']['schema']['properties']['visibility']['enum']);

        $upload = $paths['/projects/{project}/versions/{version}/uploads']['post']['requestBody']['content'];
        $this->assertArrayHasKey('multipart/form-data', $upload, 'a file is sent as a form');
        $this->assertSame(['type' => 'string', 'format' => 'binary'], $upload['multipart/form-data']['schema']['properties']['archive']);

        $list = $paths['/audit-events']['get']['parameters'];
        $query = array_values(array_filter($list, static fn (array $parameter): bool => $parameter['in'] === 'query'));
        $this->assertNotSame([], $query, 'a read\'s filters are query parameters');
        $this->assertArrayNotHasKey('requestBody', $paths['/audit-events']['get']);
    }

    /**
     * The declaration as PHP, for the regeneration above.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $fields
     */
    private static function source(array $fields): string
    {
        return "<?php\n\n// SPDX-FileCopyrightText: 2026 The DocUp contributors\n// SPDX-License-Identifier: Apache-2.0\n\ndeclare(strict_types=1);\n\nnamespace App\\Api;\n\n"
            ."/**\n * 🛑 Generated: what each `api/v3` route takes, read from its own validation\n * rules by `Tests\\Support\\ApiRequestRules` (RM-831, §8.19.1).\n *\n"
            ." * Do not edit by hand. `OpenApiRequestsTest` fails when this differs from\n * the rules, and its docblock says how to regenerate it.\n */\n"
            ."final class RequestFields\n{\n    /** @var array<string, array<string, array<string, mixed>>> route name => field => declaration */\n"
            .'    public const array FIELDS = '.self::export($fields, 1).";\n}\n";
    }

    private static function export(mixed $value, int $depth): string
    {
        if (! is_array($value)) {
            return var_export($value, true);
        }

        if ($value === []) {
            return '[]';
        }

        // A field whose declaration holds no array but a list of values is one line: the file stays readable, and short.
        $flat = array_filter($value, static fn (mixed $item): bool => is_array($item) && ! array_is_list($item)) === [];

        if ($flat && $depth >= 3) {
            $parts = [];

            foreach ($value as $key => $item) {
                $parts[] = (array_is_list($value) ? '' : var_export($key, true).' => ').(is_array($item) ? '['.implode(', ', array_map(static fn (mixed $v): string => var_export($v, true), $item)).']' : var_export($item, true));
            }

            return '['.implode(', ', $parts).']';
        }

        $pad = str_repeat('    ', $depth + 1);
        $lines = [];

        foreach ($value as $key => $item) {
            $lines[] = $pad.(array_is_list($value) ? '' : var_export($key, true).' => ').self::export($item, $depth + 1).',';
        }

        return "[\n".implode("\n", $lines)."\n".str_repeat('    ', $depth).']';
    }
}
