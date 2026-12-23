<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\OpenApi;

use App\Artifacts\OpenApi\OperationIndex;
use PHPUnit\Framework\TestCase;

/**
 * §8.23.8: "Every operation MUST have a renderer-independent address,
 * `#op/<operationId>`, or `#op/<method>-<path>` slugified when it has no
 * `operationId`."
 *
 * The vectors are shared with the reader's browser, which computes the same
 * addresses from the same document; this test holds the PHP side to them.
 */
final class OperationIndexTest extends TestCase
{
    public function test_every_address_matches_the_shared_vectors(): void
    {
        $vectors = self::vectors();
        $index = OperationIndex::of($vectors->document);

        $this->assertSame($vectors->operations, array_column($index->operations, 'address'));
        $this->assertSame($vectors->tags, array_column($index->tags, 'address'));

        foreach (get_object_vars($vectors->fragments) as $address => $fragment) {
            $this->assertSame($fragment, OperationIndex::fragment((string) $address));
        }
    }

    /**
     * 🛑 RM-543 (§8.23.2): fifty thousand operations sharing one id are
     * indexed in about the time of fifty thousand distinct ones. Counting
     * every suffix again from 2 took minutes, with an ingest worker held the
     * whole time, and the addresses are the same either way.
     */
    public function test_a_repeated_operation_id_costs_one_step_each(): void
    {
        $paths = new \stdClass;

        for ($i = 0; $i < 50_000; $i++) {
            $paths->{'/p'.$i} = (object) ['get' => (object) ['operationId' => 'a']];
        }

        $began = hrtime(true);
        $index = OperationIndex::of((object) ['openapi' => '3.1.0', 'paths' => $paths]);
        $seconds = (hrtime(true) - $began) / 1e9;

        $this->assertSame('op/a', $index->operations[0]['address']);
        $this->assertSame('op/a-2', $index->operations[1]['address']);
        $this->assertSame('op/a-50000', $index->operations[49_999]['address']);
        $this->assertLessThan(5.0, $seconds, 'allocation is quadratic again');
    }

    public function test_an_operation_carries_what_search_and_navigation_read(): void
    {
        $document = json_decode((string) json_encode([
            'swagger' => '2.0',
            'info' => ['title' => 'Two', 'version' => '1'],
            'parameters' => ['Limit' => ['name' => 'limit', 'in' => 'query', 'type' => 'integer']],
            'paths' => ['/pets' => [
                'parameters' => [['$ref' => '#/parameters/Limit']],
                'post' => [
                    'operationId' => 'addPet',
                    'summary' => 'Add a **pet**',
                    'description' => "Adds a pet.\n\n<script>alert(1)</script>Really.",
                    'tags' => ['pets'],
                    'parameters' => [['name' => 'body', 'in' => 'body', 'schema' => ['properties' => ['name' => [], 'age' => []]]]],
                ],
            ]],
        ]));
        $this->assertInstanceOf(\stdClass::class, $document);

        $operation = OperationIndex::of($document)->operations[0];

        $this->assertSame('op/addPet', $operation['address']);
        $this->assertSame('Add a pet', $operation['summary'], 'Markdown removed');
        $this->assertSame('Adds a pet. alert(1)Really.', $operation['description'], 'markup removed, text kept');
        $this->assertSame(['limit', 'name', 'age'], $operation['parameters']);
        $this->assertSame(['pets'], $operation['tags']);
    }

    private static function vectors(): \stdClass
    {
        $vectors = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/openapi/addresses.json'));
        self::assertInstanceOf(\stdClass::class, $vectors);

        return $vectors;
    }
}
