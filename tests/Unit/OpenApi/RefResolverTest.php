<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\OpenApi;

use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\OpenApi\OpenApiSources;
use App\Artifacts\OpenApi\RefResolver;
use App\Artifacts\RejectionCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.23.2's rule for `$ref`: "A `$ref` MUST resolve to a JSON pointer in
 * the same document or to a relative path inside `openapi/`. An absolute
 * URI, an absolute path, a `..` that leaves the directory or a symbolic link
 * MUST be refused, and ingest MUST make no network request."
 *
 * Every refusal here is decided from the string and the list of files the
 * artifact holds. No case reaches a parser, and none could reach a network:
 * {@see RefResolver} returns a key of {@see OpenApiSources} or throws.
 */
final class RefResolverTest extends TestCase
{
    private OpenApiSources $sources;

    protected function setUp(): void
    {
        $this->sources = new OpenApiSources([
            'api.yaml' => "openapi: 3.1.0\n",
            'paths/pets.yaml' => "get: {}\n",
            'schemas/pet.yaml' => "type: object\n",
            'schemas/pet {v2}.json' => '{}',
            'notes/readme.md' => "# Notes\n",
        ]);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: list<string>}> */
    public static function resolvable(): iterable
    {
        yield 'a local pointer' => ['#/components/schemas/Pet', 'api.yaml', 'api.yaml', ['components', 'schemas', 'Pet']];
        yield 'the whole local document' => ['#', 'api.yaml', 'api.yaml', []];
        yield 'a sibling file' => ['pet.yaml', 'schemas/pet.yaml', 'schemas/pet.yaml', []];
        yield 'a file in a subdirectory' => ['paths/pets.yaml', 'api.yaml', 'paths/pets.yaml', []];
        yield 'up and back down' => ['../schemas/pet.yaml#/properties', 'paths/pets.yaml', 'schemas/pet.yaml', ['properties']];
        yield 'up to the root document' => ['../api.yaml#/info', 'paths/pets.yaml', 'api.yaml', ['info']];
        yield 'a dot segment' => ['./schemas/pet.yaml', 'api.yaml', 'schemas/pet.yaml', []];
        yield 'percent-encoded path and pointer' => ['schemas/pet%20%7Bv2%7D.json#/paths/~1pets~1%7Bid%7D', 'api.yaml', 'schemas/pet {v2}.json', ['paths', '/pets/{id}']];
    }

    /** @param list<string> $pointer */
    #[DataProvider('resolvable')]
    public function test_a_reference_inside_openapi_resolves(string $ref, string $file, string $target, array $pointer): void
    {
        $this->assertSame([$target, $pointer], RefResolver::resolve($ref, $file, '/x', $this->sources));
    }

    /** @return iterable<string, array{0: string, 1: string, 2: RejectionCode}> */
    public static function refused(): iterable
    {
        // 🛑 Server-side request forgery: every scheme, and a host with none.
        yield 'https' => ['https://evil.example/schema.json', 'api.yaml', RejectionCode::OpenApiRefRemote];
        yield 'http' => ['http://169.254.169.254/latest/meta-data/', 'api.yaml', RejectionCode::OpenApiRefRemote];
        yield 'file' => ['file:///etc/passwd', 'api.yaml', RejectionCode::OpenApiRefRemote];
        yield 'urn' => ['urn:example:schema', 'api.yaml', RejectionCode::OpenApiRefRemote];
        yield 'data' => ['data:application/json,{}', 'api.yaml', RejectionCode::OpenApiRefRemote];
        yield 'an upper-case scheme' => ['HTTPS://evil.example/', 'api.yaml', RejectionCode::OpenApiRefRemote];
        yield 'a network-path reference' => ['//evil.example/schema.json', 'api.yaml', RejectionCode::OpenApiRefRemote];
        yield 'a drive letter' => ['C:/Windows/win.ini', 'api.yaml', RejectionCode::OpenApiRefRemote];

        // 🛑 Path traversal out of openapi/.
        yield 'an absolute path' => ['/etc/passwd', 'api.yaml', RejectionCode::OpenApiRefEscape];
        yield 'a .. from the root' => ['../html/index.html', 'api.yaml', RejectionCode::OpenApiRefEscape];
        yield 'a .. past the root from below' => ['../../secret.yaml', 'paths/pets.yaml', RejectionCode::OpenApiRefEscape];
        yield 'an encoded ..' => ['%2e%2e/secret.yaml', 'api.yaml', RejectionCode::OpenApiRefEscape];
        yield 'a backslash' => ['..\\..\\secret.yaml', 'paths/pets.yaml', RejectionCode::OpenApiRefEscape];

        yield 'a missing file' => ['schemas/dog.yaml', 'api.yaml', RejectionCode::OpenApiRefMissing];
        yield 'a missing sibling' => ['dog.yaml', 'schemas/pet.yaml', RejectionCode::OpenApiRefMissing];
        yield 'an anchor fragment' => ['#Pet', 'api.yaml', RejectionCode::OpenApiRefUnsupported];
        yield 'a query string' => ['schemas/pet.yaml?raw=1', 'api.yaml', RejectionCode::OpenApiRefUnsupported];
        yield 'a file that is not JSON or YAML' => ['notes/readme.md', 'api.yaml', RejectionCode::OpenApiRefUnsupported];
        yield 'a control character' => ["schemas/pet.yaml\0.php", 'api.yaml', RejectionCode::OpenApiRefUnsupported];
    }

    #[DataProvider('refused')]
    public function test_a_reference_outside_openapi_is_refused_naming_the_file_and_pointer(string $ref, string $file, RejectionCode $code): void
    {
        try {
            RefResolver::resolve($ref, $file, '/paths/~1pets/get', $this->sources);
        } catch (IngestRejected $rejected) {
            $this->assertSame($code, $rejected->rejection);
            $this->assertSame('openapi/'.$file, $rejected->entry, 'the refusal names the file');
            $this->assertStringContainsString('/paths/~1pets/get', (string) $rejected->detail, 'and the JSON pointer');

            return;
        }

        $this->fail("[{$ref}] was resolved.");
    }
}
