<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\OpenApi;

use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\OpenApi\Bundler;
use App\Artifacts\OpenApi\OpenApiSources;
use App\Artifacts\RejectionCode;
use PHPUnit\Framework\TestCase;

/**
 * §8.23.2: "Reference cycles stay internal references. Each reference is
 * stored as one bundled JSON document beside its sources."
 *
 * The properties that matter to a reader's browser: one document, no `$ref`
 * left that names a file, cycles that still terminate, and schemas under the
 * names both renderers display. And to DocUp: the same input gives the same
 * bytes, so the digest recorded with the build means something.
 */
final class BundlerTest extends TestCase
{
    public function test_files_are_inlined_and_every_remaining_reference_is_local(): void
    {
        $bundle = $this->bundle(self::petstore());

        $json = (string) json_encode($bundle);
        $this->assertDoesNotMatchRegularExpression('/"\$ref":"[^#]/', $json, 'no $ref names a file');

        $pets = $bundle->paths->{'/pets'};
        $this->assertSame('listPets', $pets->get->operationId, 'the path item is inlined where it was referenced');
        $this->assertSame('#/components/schemas/Pet', $pets->get->responses->{'200'}->content->{'application/json'}->schema->items->{'$ref'});
        $this->assertSame('#/components/schemas/Pet', $pets->post->requestBody->content->{'application/json'}->schema->{'$ref'});
        $this->assertSame('#/components/schemas/Error', $pets->get->responses->default->content->{'application/json'}->schema->{'$ref'}, 'a reference back into the root stays a reference');
    }

    public function test_a_root_component_that_is_a_file_keeps_its_name(): void
    {
        $bundle = $this->bundle(self::petstore());
        $schemas = $bundle->components->schemas;

        $this->assertSame(['Pet', 'Error'], array_keys(get_object_vars($schemas)), 'no second name for the same schema');
        $this->assertSame('object', $schemas->Pet->type);
    }

    public function test_a_cycle_stays_a_reference(): void
    {
        $bundle = $this->bundle(self::petstore());

        $this->assertSame('#/components/schemas/Pet', $bundle->components->schemas->Pet->properties->parent->{'$ref'});
    }

    public function test_the_same_files_give_the_same_bytes(): void
    {
        $first = json_encode($this->bundle(self::petstore()));
        $second = json_encode($this->bundle(array_reverse(self::petstore(), true)));

        $this->assertSame($first, $second, 'the order the files arrive in changes nothing');
    }

    public function test_a_schema_file_with_no_slot_is_lifted_out_under_a_free_name(): void
    {
        $files = [
            'api.yaml' => <<<'YAML'
                openapi: 3.1.0
                info: {title: Names, version: '1'}
                paths:
                  /a:
                    get:
                      responses:
                        '200':
                          description: ok
                          content:
                            application/json:
                              schema:
                                $ref: schemas/pet.yaml
                  /b:
                    get:
                      responses:
                        '200':
                          description: ok
                          content:
                            application/json:
                              schema:
                                $ref: other/pet.yaml
                components:
                  schemas:
                    pet: {type: string}
                YAML,
            'schemas/pet.yaml' => "type: object\n",
            'other/pet.yaml' => "type: array\n",
        ];

        $bundle = $this->bundle($files);
        $schemas = $bundle->components->schemas;

        $this->assertSame(['pet', 'pet-2', 'pet-3'], array_keys(get_object_vars($schemas)), 'numbered past the root name and each other');
        $this->assertSame('string', $schemas->pet->type, "the author's own schema is untouched");
        $this->assertSame('#/components/schemas/pet-2', $bundle->paths->{'/a'}->get->responses->{'200'}->content->{'application/json'}->schema->{'$ref'});
        $this->assertSame('#/components/schemas/pet-3', $bundle->paths->{'/b'}->get->responses->{'200'}->content->{'application/json'}->schema->{'$ref'});
    }

    public function test_swagger_two_lifts_schemas_into_definitions(): void
    {
        $files = [
            'api.json' => (string) json_encode([
                'swagger' => '2.0',
                'info' => ['title' => 'Two', 'version' => '1'],
                'paths' => ['/u' => ['get' => ['responses' => ['200' => ['description' => 'ok', 'schema' => ['$ref' => 'user.json']]]]]],
            ]),
            'user.json' => '{"type":"object"}',
        ];

        $bundle = $this->bundle($files, 'api.json', 2);

        $this->assertSame('#/definitions/user', $bundle->paths->{'/u'}->get->responses->{'200'}->schema->{'$ref'});
        $this->assertSame('object', $bundle->definitions->user->type);
    }

    public function test_a_reference_keeps_its_siblings(): void
    {
        $files = [
            'api.yaml' => <<<'YAML'
                openapi: 3.1.0
                info: {title: Siblings, version: '1'}
                paths:
                  /a:
                    $ref: a.yaml
                    summary: Overridden
                YAML,
            'a.yaml' => "summary: Original\nget: {responses: {'200': {description: ok}}}\n",
        ];

        $this->assertSame('Overridden', $this->bundle($files)->paths->{'/a'}->summary);
    }

    public function test_empty_objects_stay_objects_and_dates_stay_strings(): void
    {
        $files = [
            'api.yaml' => "openapi: 3.1.0\ninfo: {title: Shapes, version: '1'}\npaths: {}\ncomponents:\n  schemas:\n    Any: {}\n    When: {type: string, example: 2026-01-01}\n",
        ];

        $json = (string) json_encode($this->bundle($files));

        $this->assertStringContainsString('"paths":{}', $json);
        $this->assertStringContainsString('"Any":{}', $json);
        $this->assertStringContainsString('"example":"2026-01-01"', $json);
    }

    /**
     * 🛑 An unquoted timestamp keeps the text its author wrote. Parsed as a
     * date, each of these came back changed (RM-790, B11-19).
     */
    public function test_an_unquoted_timestamp_keeps_its_text(): void
    {
        $values = ['2020-01-01T00:00:00Z', '2020-01-01T10:00:00.123Z', '0000-00-00', '2026-01-01', '2020-01-01T10:00:00+01:00'];
        $schemas = '';

        foreach ($values as $i => $value) {
            $schemas .= "    Block{$i}: {type: string, example: {$value}}\n    Plain{$i}:\n      type: string\n      example: {$value} # a comment\n      enum:\n        - {$value}\n";
        }

        $files = [
            'api.yaml' => "openapi: 3.1.0\ninfo:\n  title: Dates\n  version: '1'\n  description: |\n    example: 2020-01-01T00:00:00Z\npaths: {}\ncomponents:\n  schemas:\n".$schemas,
        ];

        $bundle = $this->bundle($files);

        foreach ($values as $i => $value) {
            $this->assertSame($value, $bundle->components->schemas->{"Block{$i}"}->example, "flow form of {$value}");
            $this->assertSame($value, $bundle->components->schemas->{"Plain{$i}"}->example, "block form of {$value}");
            $this->assertSame([$value], $bundle->components->schemas->{"Plain{$i}"}->enum, "list form of {$value}");
        }

        // A block scalar is text, and stays exactly as written.
        $this->assertSame("example: 2020-01-01T00:00:00Z\n", $bundle->info->description);
    }

    /**
     * 🛑 A `$ref` in an example, a default, a const or an enum is data, and
     * is copied as it is. The same `$ref` where a schema goes is still
     * followed, and still refused when it is remote (RM-790, B10-15).
     */
    public function test_a_ref_inside_an_example_is_data(): void
    {
        $files = [
            'api.yaml' => <<<'YAML'
                openapi: 3.1.0
                info: {title: Data, version: '1'}
                paths: {}
                components:
                  schemas:
                    Accepted:
                      type: object
                      example: {$ref: 'https://example.com/schema.json'}
                      default: {$ref: './other.yaml'}
                      const: {$ref: '#/nowhere'}
                      enum: [{$ref: 'https://example.com/a.json'}]
                      examples: [{$ref: 'https://example.com/b.json'}]
                      properties:
                        default: {$ref: './named.yaml'}
                  examples:
                    default:
                      value: {$ref: 'https://example.com/c.json'}
                YAML,
            'named.yaml' => "type: string\n",
        ];

        $bundle = $this->bundle($files);
        $accepted = $bundle->components->schemas->Accepted;

        $this->assertSame('https://example.com/schema.json', $accepted->example->{'$ref'});
        $this->assertSame('./other.yaml', $accepted->default->{'$ref'});
        $this->assertSame('#/nowhere', $accepted->const->{'$ref'});
        $this->assertSame('https://example.com/a.json', $accepted->enum[0]->{'$ref'});
        $this->assertSame('https://example.com/b.json', $accepted->examples[0]->{'$ref'});
        $this->assertSame('https://example.com/c.json', $bundle->components->examples->default->value->{'$ref'});

        // A property called `default` is a schema, and its reference was followed.
        $this->assertStringStartsWith('#/components/schemas/', $accepted->properties->default->{'$ref'});

        $this->assertRefused(RejectionCode::OpenApiRefRemote, [
            'api.yaml' => "openapi: 3.1.0\ninfo: {title: Remote, version: '1'}\npaths: {}\ncomponents:\n  schemas:\n    Remote:\n      \$ref: 'https://example.com/schema.json'\n",
        ]);
    }

    /**
     * 🛑 A discriminator mapping that names a file is rewritten to where the
     * bundle put that schema. It named a file the bundle did not hold, so the
     * variant could not be chosen (RM-790, B10-14). A bare name is kept.
     */
    public function test_a_discriminator_mapping_follows_its_schema_into_the_bundle(): void
    {
        foreach (['yaml', 'json'] as $format) {
            $dog = $format === 'yaml' ? "type: object\nproperties: {bark: {type: boolean}}\n" : '{"type": "object", "properties": {"bark": {"type": "boolean"}}}';
            $files = [
                'api.yaml' => <<<YAML
                    openapi: 3.1.0
                    info: {title: Pets, version: '1'}
                    paths: {}
                    components:
                      schemas:
                        Cat: {type: object}
                        Pet:
                          oneOf:
                            - \$ref: './schemas/dog.{$format}'
                            - \$ref: '#/components/schemas/Cat'
                          discriminator:
                            propertyName: type
                            mapping:
                              dog: './schemas/dog.{$format}'
                              cat: Cat
                    YAML,
                "schemas/dog.{$format}" => $dog,
            ];

            $pet = $this->bundle($files)->components->schemas->Pet;

            $this->assertSame($pet->oneOf[0]->{'$ref'}, $pet->discriminator->mapping->dog, "{$format}: the mapping and the oneOf name the same schema");
            $this->assertStringStartsWith('#/components/schemas/', $pet->discriminator->mapping->dog);
            $this->assertSame('Cat', $pet->discriminator->mapping->cat);
        }

        $this->assertRefused(RejectionCode::OpenApiRefMissing, [
            'api.yaml' => "openapi: 3.1.0\ninfo: {title: Missing, version: '1'}\npaths: {}\ncomponents:\n  schemas:\n    Pet:\n      discriminator:\n        propertyName: type\n        mapping: {dog: './schemas/missing.yaml#/nowhere'}\n",
            'schemas/missing.yaml' => "type: object\n",
        ]);
    }

    public function test_a_reference_that_is_only_itself_is_refused(): void
    {
        $files = [
            'api.yaml' => "openapi: 3.1.0\ninfo: {title: Loop, version: '1'}\npaths:\n  /a:\n    \$ref: a.yaml\n",
            'a.yaml' => "\$ref: a.yaml\n",
        ];

        $this->assertRefused(RejectionCode::OpenApiRefUnsupported, $files);
    }

    public function test_a_pointer_that_names_nothing_is_refused(): void
    {
        $files = [
            'api.yaml' => "openapi: 3.1.0\ninfo: {title: Missing, version: '1'}\npaths:\n  /a:\n    \$ref: a.yaml#/nowhere\n",
            'a.yaml' => "get: {}\n",
        ];

        $this->assertRefused(RejectionCode::OpenApiRefMissing, $files);
    }

    /**
     * @param  array<string, string>  $files
     */
    private function bundle(array $files, string $root = 'api.yaml', int $major = 3): \stdClass
    {
        $sources = new OpenApiSources($files);
        $document = $sources->tree($root);
        $this->assertInstanceOf(\stdClass::class, $document);

        return Bundler::bundle($sources, $root, $document, $major);
    }

    /** @param  array<string, string>  $files */
    private function assertRefused(RejectionCode $code, array $files): void
    {
        try {
            $this->bundle($files);
        } catch (IngestRejected $rejected) {
            $this->assertSame($code, $rejected->rejection);

            return;
        }

        $this->fail('The documents were bundled.');
    }

    /** @return array<string, string> the three-file fixture, keyed as under openapi/ */
    private static function petstore(): array
    {
        $directory = dirname(__DIR__, 2).'/Fixtures/openapi/petstore';

        return [
            'api.yaml' => (string) file_get_contents($directory.'/petstore.yaml'),
            'paths/pets.yaml' => str_replace('../petstore.yaml', '../api.yaml', (string) file_get_contents($directory.'/paths/pets.yaml')),
            'schemas/pet.yaml' => (string) file_get_contents($directory.'/schemas/pet.yaml'),
        ];
    }
}
