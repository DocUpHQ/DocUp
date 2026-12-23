<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Artifacts\ArtifactIngestor;
use App\Artifacts\ChromeInjector;
use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\IngestResult;
use App\Artifacts\LocalArtifactStore;
use App\Artifacts\OpenApi\MemoryBudget;
use App\Artifacts\OpenApi\OpenApiCaps;
use App\Artifacts\OpenApi\OpenApiIngest;
use App\Artifacts\RejectionCode;
use App\Composition\Navigation\NavFragment;
use App\Egress\HardenedEgressClient;
use App\Support\Uuid;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\IngestsArchives;
use Tests\TestCase;

/**
 * 🛑 §8.23.1 and §8.23.2, through the one ingest path (§8.8.2).
 *
 * > "An OpenAPI document MUST be first-class content of a build artifact. The
 * > output contract gains `$DOCUP_OUTPUT/openapi/` (§8.4.5), and a direct
 * > upload (§8.19.6) accepts the same directory, so a built and an uploaded
 * > reference take one ingest path."
 *
 * A runner's export and an upload are both an archive handed to
 * {@see ArtifactIngestor::ingest()}, so this file drives that method with
 * archives; {@see OpenApiPublishTest} takes the same archives through the
 * publisher to the database.
 */
final class OpenApiIngestTest extends TestCase
{
    use IngestsArchives;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootIngest();
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();

        parent::tearDown();
    }

    public function test_an_archive_holding_only_a_split_document_is_accepted_bundled_and_recorded(): void
    {
        $result = $this->ingestor()->ingest($this->buildId, $this->tar('petstore', self::petstore()));

        $this->assertCount(1, $result->apiReferences);
        $reference = $result->apiReferences[0];

        $this->assertSame('petstore', $reference->name);
        $this->assertSame('openapi/petstore.yaml', $reference->source);
        $this->assertSame('3.1.0', $reference->version);
        $this->assertSame('Petstore', $reference->title);
        $this->assertSame(3, $reference->operations);
        $this->assertSame([], $reference->findings, 'the fixture is a valid 3.1 document');

        // §8.23.2: stored beside its sources, at the path the page fetches.
        $this->assertSame($reference->bundle, $this->stored($this->buildId, 'html/openapi/petstore/openapi.json'));
        $this->assertSame(self::petstore()['openapi/schemas/pet.yaml'], $this->stored($this->buildId, 'openapi/schemas/pet.yaml'));

        $paths = $result->manifest->paths();
        $this->assertContains('html/openapi/petstore/openapi.json', $paths, 'the manifest lists the bundle');
        $this->assertContains('openapi/petstore.yaml', $paths, 'and the sources');
        $this->assertSame(['html', 'openapi'], $result->formats());

        $bundle = json_decode($reference->bundle);
        $this->assertInstanceOf(\stdClass::class, $bundle);
        $this->assertSame('#/components/schemas/Pet', $bundle->components->schemas->Pet->properties->parent->{'$ref'});
    }

    /**
     * 🛑 A name of digits alone is a name. PHP makes the key `2024` an integer,
     * and a valid `openapi/2024.yaml` could never be published, while a stray
     * top-level file `123` was a 500 rather than its refusal (RM-790, B10-11).
     */
    public function test_a_name_of_digits_is_published_or_refused_by_its_rule(): void
    {
        $files = self::petstore() + [
            'openapi/2024.yaml' => "openapi: 3.1.0\ninfo:\n  title: The 2024 API\n  version: '1'\npaths: {}\n",
        ];

        $result = $this->ingestor()->ingest($this->buildId, $this->tar('digits', $files));
        $names = array_map(static fn ($reference): string => $reference->name, $result->apiReferences);
        $this->assertContains('2024', $names);

        $refused = $this->refusal($this->ingestor(), $this->tar('stray', ['123' => 'x', 'html/index.html' => '<p>hi</p>']));
        $this->assertSame(RejectionCode::UnknownOutputDirectory, $refused->rejection);
    }

    public function test_the_same_upload_twice_gives_the_same_digest(): void
    {
        $first = $this->ingestor()->ingest(Uuid::v7(), $this->tar('once', self::petstore()));
        $second = $this->ingestor()->ingest(Uuid::v7(), $this->tar('twice', self::petstore()));

        // The bundle, not the html/ output: the pages are injected with their
        // build's id (§8.15.1), so two builds' pages differ by design.
        $this->assertSame($first->apiReferences[0]->digest(), $second->apiReferences[0]->digest());
        $this->assertSame($first->apiReferences[0]->nav, $second->apiReferences[0]->nav);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: int}> */
    public static function versions(): iterable
    {
        yield 'Swagger 2.0' => ['swagger-2.0.json', 'api.json', '2.0', 1];
        yield 'OpenAPI 3.0' => ['openapi-3.0.yaml', 'api.yaml', '3.0.3', 1];
        yield 'OpenAPI 3.1' => ['petstore/petstore.yaml', 'api.yaml', '3.1.0', 1];
        yield 'OpenAPI 3.2' => ['openapi-3.2.yaml', 'api.yml', '3.2.0', 2];
    }

    /** 🛑 §8.23.1: "Swagger 2.0 and OpenAPI 3.0, 3.1 and 3.2 MUST be accepted". */
    #[DataProvider('versions')]
    public function test_every_supported_version_ingests(string $fixture, string $as, string $version, int $operations): void
    {
        $bytes = self::fixture($fixture);

        // The 3.1 petstore without its other two files is one get operation.
        if ($fixture === 'petstore/petstore.yaml') {
            $bytes = (string) preg_replace('/\n  \/pets:\n    \$ref: paths\/pets.yaml/', '', $bytes);
            $bytes = str_replace('$ref: schemas/pet.yaml', 'type: object', $bytes);
        }

        $result = $this->ingestor()->ingest($this->buildId, $this->tar('version', ['openapi/'.$as => $bytes]));

        $this->assertSame($version, $result->apiReferences[0]->version);
        $this->assertSame($operations, $result->apiReferences[0]->operations);
        $this->assertSame('api', $result->apiReferences[0]->name);
    }

    public function test_an_unquoted_swagger_two_is_stored_as_the_string_two_point_zero(): void
    {
        $result = $this->ingestor()->ingest($this->buildId, $this->tar('unquoted', [
            'openapi/api.yaml' => "swagger: 2.0\ninfo: {title: Unquoted, version: '1'}\npaths: {}\n",
        ]));

        $this->assertStringContainsString('"swagger":"2.0"', $result->apiReferences[0]->bundle);
    }

    /**
     * §8.23.2: "Every refusal carries a stable identifier and names the file
     * and JSON pointer." 🛑 And §8.8.2: nothing of a refused tree is stored.
     *
     * @return iterable<string, array{0: array<string, string>, 1: RejectionCode, 2: string, 3: string}>
     */
    public static function refused(): iterable
    {
        $document = static fn (string $paths): string => "openapi: 3.1.0\ninfo: {title: Hostile, version: '1'}\npaths:\n".$paths;

        yield 'an https $ref' => [
            ['openapi/api.yaml' => $document("  /a:\n    \$ref: 'https://evil.example/a.yaml'\n")],
            RejectionCode::OpenApiRefRemote, 'openapi/api.yaml', '/paths/~1a',
        ];
        yield 'a file: $ref' => [
            ['openapi/api.yaml' => $document("  /a:\n    \$ref: 'file:///etc/passwd'\n")],
            RejectionCode::OpenApiRefRemote, 'openapi/api.yaml', '/paths/~1a',
        ];
        yield 'a .. escape' => [
            ['openapi/api.yaml' => $document("  /a:\n    \$ref: ../html/index.html\n"), 'html/index.html' => '<p>x</p>'],
            RejectionCode::OpenApiRefEscape, 'openapi/api.yaml', '/paths/~1a',
        ];
        yield 'a YAML alias' => [
            ['openapi/api.yaml' => $document("  /a: &a {get: {responses: {}}}\n  /b: *a\n")],
            RejectionCode::OpenApiYamlAlias, 'openapi/api.yaml', 'line',
        ];
        yield 'version 4.0.0' => [
            ['openapi/api.yaml' => "openapi: 4.0.0\ninfo: {title: Future, version: '1'}\n"],
            RejectionCode::OpenApiUnsupportedVersion, 'openapi/api.yaml', '4.0.0',
        ];
        yield 'two files with one name' => [
            ['openapi/api.json' => '{"openapi":"3.1.0"}', 'openapi/api.yaml' => "openapi: 3.1.0\n"],
            RejectionCode::OpenApiDuplicateName, 'openapi/api.yaml', 'openapi/api.json',
        ];
        yield 'a capital letter in the name' => [
            ['openapi/Petstore.yaml' => "openapi: 3.1.0\n"],
            RejectionCode::OpenApiInvalidName, 'openapi/Petstore.yaml', '<name>',
        ];
        yield 'a file that is not a document' => [
            ['openapi/README.md' => "# API\n"],
            RejectionCode::OpenApiInvalidName, 'openapi/README.md', '<name>',
        ];
        yield 'a $ref to a missing file' => [
            ['openapi/api.yaml' => $document("  /a:\n    \$ref: paths/a.yaml\n")],
            RejectionCode::OpenApiRefMissing, 'openapi/api.yaml', '/paths/~1a',
        ];
        yield 'two YAML documents in one file' => [
            ['openapi/api.yaml' => "openapi: 3.1.0\n---\nopenapi: 3.0.0\n"],
            RejectionCode::OpenApiMultipleDocuments, 'openapi/api.yaml', 'line',
        ];
        yield 'not JSON' => [
            ['openapi/api.json' => '{"openapi": "3.1.0",'],
            RejectionCode::OpenApiUnparseable, 'openapi/api.json', 'Syntax error',
        ];
        yield 'a PHP object tag' => [
            ['openapi/api.yaml' => "openapi: 3.1.0\nx: !php/object 'O:8:\"stdClass\":0:{}'\n"],
            RejectionCode::OpenApiUnparseable, 'openapi/api.yaml', 'disabled',
        ];
        yield 'a page DocUp reserves' => [
            ['html/index.html' => '<p>x</p>', 'html/openapi/api/index.html' => '<p>fake</p>'],
            RejectionCode::OpenApiReservedPath, 'html/openapi/api/index.html', '',
        ];
    }

    /** @param  array<string, string>  $files */
    #[DataProvider('refused')]
    public function test_a_hostile_document_is_refused_and_nothing_is_stored(array $files, RejectionCode $code, string $entry, string $detail): void
    {
        $rejected = $this->refusal($this->ingestor(), $this->tar('hostile', $files));

        $this->assertSame($code, $rejected->rejection, (string) $rejected->getMessage());
        $this->assertSame($entry, $rejected->entry);
        $this->assertStringContainsString($detail, (string) $rejected->detail);
        $this->assertSame([], Storage::disk('artifacts')->allFiles(), '§8.8.2: nothing of a refused tree is stored');
    }

    /** 🛑 §8.23.2's per-file cap, from the declared size, before a byte is parsed. */
    public function test_a_seventeen_mebibyte_document_is_refused(): void
    {
        $big = "openapi: 3.1.0\ninfo: {title: Big, version: '1'}\ndescription: ".str_repeat('a', 17 * 1024 * 1024)."\n";

        $rejected = $this->refusal($this->ingestor(), $this->tar('big', ['openapi/api.yaml' => $big]));

        $this->assertSame(RejectionCode::OpenApiFileTooLarge, $rejected->rejection);
        $this->assertSame('openapi/api.yaml', $rejected->entry);
    }

    public function test_two_hundred_and_one_files_are_refused(): void
    {
        $files = ['openapi/api.yaml' => "openapi: 3.1.0\n"];

        for ($i = 1; $i <= 200; $i++) {
            $files['openapi/schemas/s'.$i.'.yaml'] = "type: object\n";
        }

        $rejected = $this->refusal($this->ingestor(), $this->tar('many', $files));

        $this->assertSame(RejectionCode::OpenApiTooManyFiles, $rejected->rejection);
    }

    public function test_the_total_and_depth_caps_bite_and_can_only_be_lowered(): void
    {
        $lowered = new ArtifactIngestor(
            new LocalArtifactStore('artifacts'),
            $this->caps,
            $this->chrome,
            new OpenApiIngest(new OpenApiCaps(fileBytes: 1024, totalBytes: 1500, files: 10, depth: 4)),
        );

        $total = $this->refusal($lowered, $this->tar('total', [
            'openapi/a.yaml' => "openapi: 3.1.0\n".str_repeat('#', 900)."\n",
            'openapi/b.yaml' => "openapi: 3.1.0\n".str_repeat('#', 900)."\n",
        ]));
        $this->assertSame(RejectionCode::OpenApiTotalTooLarge, $total->rejection);

        $deep = $this->refusal($lowered, $this->tar('deep', [
            'openapi/a.json' => '{"openapi":"3.1.0","x":{"a":{"b":{"c":{"d":{}}}}}}',
        ]));
        $this->assertSame(RejectionCode::OpenApiTooDeep, $deep->rejection);

        config(['artifacts.openapi.file_bytes' => 64 * 1024 * 1024, 'artifacts.openapi.depth' => 8]);
        $caps = OpenApiCaps::fromConfig();
        $this->assertSame(OpenApiCaps::FILE_BYTES, $caps->fileBytes, 'a raised cap is read as the default');
        $this->assertSame(8, $caps->depth, 'a lowered one is kept');
    }

    /**
     * 🛑 A parse that would exhaust the worker's memory is refused with an
     * identifier, never attempted: measured, a parsed document is about
     * fifteen times its size (MemoryBudget).
     */
    /**
     * 🛑 RM-549 (§8.23.2): a small document of tiny objects is measured by
     * its structure. 16 MiB of `{"a":1}` takes 946 MiB to decode; on its
     * bytes alone it was admitted, and the parse ended the worker with a
     * fatal error. A document of the same size that is mostly text is
     * still admitted.
     */
    public function test_a_dense_document_is_measured_by_its_structure(): void
    {
        gc_collect_cycles();
        $budget = new MemoryBudget(memory_get_usage() + MemoryBudget::DEFAULT_BYTES);
        $dense = '{"x-dense":['.rtrim(str_repeat('{"a":1},', 2_000_000), ',').']}';

        try {
            $budget->admit('openapi/dense.json', strlen($dense), yaml: false, contents: $dense);
            $this->fail('🛑 a document that decodes to about 900 MiB was admitted');
        } catch (IngestRejected $rejected) {
            $this->assertSame(RejectionCode::OpenApiMemoryExceeded, $rejected->rejection);
        }

        $text = '{"description":"'.str_repeat('words and more words ', 750_000).'"}';
        $budget->admit('openapi/text.json', strlen($text), yaml: false, contents: $text);
        $this->addToAssertionCount(1);
    }

    public function test_a_document_too_large_for_the_memory_budget_is_refused_before_it_is_parsed(): void
    {
        // The budget collects garbage before it refuses, so what is in use is measured without any.
        gc_collect_cycles();
        $tight = new ArtifactIngestor(
            new LocalArtifactStore('artifacts'),
            $this->caps,
            $this->chrome,
            new OpenApiIngest(budget: new MemoryBudget(memory_get_usage() + 1024 * 1024)),
        );

        $rejected = $this->refusal($tight, $this->tar('memory', [
            'openapi/api.yaml' => "openapi: 3.1.0\ninfo: {title: Big, version: '1'}\ndescription: ".str_repeat('a', 256 * 1024)."\n",
        ]));

        $this->assertSame(RejectionCode::OpenApiMemoryExceeded, $rejected->rejection);
        $this->assertSame('openapi/api.yaml', $rejected->entry);
        $this->assertStringContainsString('DOCUP_OPENAPI_MEMORY_MB', (string) $rejected->detail);
        $this->assertSame([], Storage::disk('artifacts')->allFiles());
    }

    /**
     * A worker that has run many jobs holds garbage PHP has not collected yet.
     * That is not memory in use, and a file that fits is not refused for it.
     */
    public function test_uncollected_garbage_does_not_refuse_a_file_that_fits(): void
    {
        gc_collect_cycles();
        $budget = new MemoryBudget(memory_get_usage() + 8 * 1024 * 1024);
        $before = memory_get_usage();

        $first = new \stdClass;
        $first->bytes = str_repeat('x', 32 * 1024 * 1024);
        $first->self = $first;
        unset($first);

        $this->assertGreaterThan($before + 30 * 1024 * 1024, memory_get_usage(), 'the garbage is there, uncollected');

        $budget->admit('openapi/api.yaml', 1024, true);

        $this->assertLessThan($before + 8 * 1024 * 1024, memory_get_usage());
    }

    /** The budget is PHP's limit for the OpenAPI ingest alone, and the image's limit afterwards. */
    public function test_the_memory_limit_is_raised_for_the_parse_and_put_back(): void
    {
        $original = (string) ini_get('memory_limit');

        // Above what the test process has already allocated, which PHP
        // will not set a limit below.
        $image = (intdiv(memory_get_usage(true), 1024 * 1024) + 64).'M';
        $budget = (intdiv(memory_get_usage(true), 1024 * 1024) + 320) * 1024 * 1024;

        try {
            ini_set('memory_limit', $image);

            $inside = (new MemoryBudget($budget))->within(static fn (): string => (string) ini_get('memory_limit'));

            $this->assertSame((string) $budget, $inside);
            $this->assertSame($image, ini_get('memory_limit'), 'put back afterwards');

            $this->assertSame($image, (new MemoryBudget(MemoryBudget::FLOOR_BYTES))->within(static fn (): string => (string) ini_get('memory_limit')), 'never lowered');
        } finally {
            ini_set('memory_limit', $original);
        }

        config(['artifacts.openapi.memory_mb' => 1]);
        $this->assertSame(MemoryBudget::FLOOR_BYTES, MemoryBudget::fromConfig()->bytes, 'never below what the application needs');
        config(['artifacts.openapi.memory_mb' => 1024]);
        $this->assertSame(1024 * 1024 * 1024, MemoryBudget::fromConfig()->bytes, 'and may be raised');
    }

    /**
     * §8.23.2: "Validation against the OpenAPI Initiative's JSON Schema for
     * the document's version is **advisory**: findings go to the ingest
     * report and the build log and never block publishing".
     */
    public function test_a_document_that_fails_the_schema_is_accepted_with_its_findings(): void
    {
        $result = $this->ingestor()->ingest($this->buildId, $this->tar('invalid', [
            'openapi/api.yaml' => "openapi: 3.1.0\ninfo: {title: Invalid, version: '1'}\npaths:\n  /a:\n    get:\n      responses: nope\n",
        ]));

        $findings = $result->apiReferences[0]->findings;
        $this->assertNotSame([], $findings);
        $this->assertStringContainsString('/paths/~1a/get/responses', implode("\n", $findings));
        $this->assertNotSame('', $this->stored($this->buildId, 'html/openapi/api/openapi.json'), 'and it is stored');
    }

    public function test_a_version_the_check_cannot_read_is_reported_as_unchecked(): void
    {
        $result = $this->ingestor()->ingest($this->buildId, $this->tar('unchecked', [
            'openapi/api.yaml' => self::fixture('openapi-3.0.yaml'),
        ]));

        $this->assertStringStartsWith('Not checked:', $result->apiReferences[0]->findings[0]);
    }

    /**
     * 🛑 §8.23.2: "ingest MUST make no network request". The architecture test
     * proves no client is reachable from the namespace; this proves a run
     * over every remote-looking `$ref` makes none.
     */
    public function test_ingest_makes_no_network_request(): void
    {
        Http::preventStrayRequests();
        // The client is final, so it cannot be mocked: resolving it at all fails the test.
        $this->app->bind(HardenedEgressClient::class, static function (): never {
            throw new \LogicException('§8.23.2: the egress client was resolved during an OpenAPI ingest.');
        });

        foreach (['https://evil.example/a.yaml', 'http://169.254.169.254/', '//evil.example/a', 'file:///etc/passwd'] as $index => $ref) {
            $rejected = $this->refusal($this->ingestor(), $this->tar('net'.$index, [
                'openapi/api.yaml' => "openapi: 3.1.0\npaths:\n  /a:\n    \$ref: '{$ref}'\n",
            ]));

            $this->assertSame(RejectionCode::OpenApiRefRemote, $rejected->rejection);
        }

        $this->ingestor()->ingest($this->buildId, $this->tar('local', self::petstore()));
    }

    /**
     * §8.4.5 as amended: an artifact with references and no `html/index.html`
     * is accepted; one with neither is still refused.
     */
    public function test_html_index_is_optional_only_beside_a_reference(): void
    {
        $result = $this->ingestor()->ingest($this->buildId, $this->tar('only', [
            'openapi/api.json' => self::fixture('swagger-2.0.json'),
        ]));
        $this->assertInstanceOf(IngestResult::class, $result);

        $rejected = $this->refusal($this->ingestor(), $this->tar('neither', ['html/guide.html' => '<p>x</p>']));
        $this->assertSame(RejectionCode::MissingHtmlIndex, $rejected->rejection);
    }

    /**
     * 🛑 §8.23.3: "The template MUST NOT inline the document or any value
     * from it but the escaped title." Read from the stored page, so what is
     * asserted is what a reader's browser receives.
     */
    public function test_a_page_carries_the_escaped_title_and_nothing_else_from_the_document(): void
    {
        $this->ingestor()->ingest($this->buildId, $this->tar('page', [
            'html/index.html' => '<!doctype html><html><head></head><body><p>Guide</p></body></html>',
            'openapi/api.yaml' => "openapi: 3.1.0\ninfo:\n  title: '</title><script>alert(1)</script>'\n  version: '1'\n"
                ."  description: UNIQUE-DESCRIPTION-TEXT\npaths:\n  /a:\n    get:\n      operationId: UNIQUE-OPERATION-ID\n"
                ."      summary: '<img src=x onerror=alert(2)>'\n      responses: {}\n",
        ]));

        $page = $this->stored($this->buildId, 'html/openapi/api/index.html');

        $this->assertStringContainsString('<title>&lt;/title&gt;&lt;script&gt;alert(1)&lt;/script&gt;</title>', $page);
        $this->assertStringNotContainsString('<script>alert', $page);
        $this->assertStringNotContainsString('onerror', $page);
        $this->assertStringNotContainsString('UNIQUE-DESCRIPTION-TEXT', $page);
        $this->assertStringNotContainsString('UNIQUE-OPERATION-ID', $page);
        $this->assertStringContainsString('src="/_/openapi/loader.js"', $page, 'renderer-neutral: the loader, never a renderer');
        $this->assertStringContainsString('data-document="openapi.json"', $page);
        $this->assertStringContainsString(ChromeInjector::LOADER_PATH, $page, 'the chrome is injected as on any page (§8.15.1)');

        $this->assertStringContainsString('Guide', $this->stored($this->buildId, 'html/index.html'), "the artifact's own root page is kept");
    }

    /** §8.23.3: "With one reference, its page is written at `html/index.html`; with several, `html/index.html` lists them." */
    public function test_a_references_only_artifact_gets_a_root_page(): void
    {
        $one = $this->ingestor()->ingest($this->buildId, $this->tar('one', ['openapi/api.json' => self::fixture('swagger-2.0.json')]));
        $root = $this->stored($this->buildId, 'html/index.html');

        $this->assertTrue($one->openApiIndexGenerated);
        $this->assertStringContainsString('data-document="openapi/api/openapi.json"', $root);
        $this->assertStringContainsString('Swagger 2.0 fixture', $root);

        $buildId = Uuid::v7();
        $two = $this->ingestor()->ingest($buildId, $this->tar('two', [
            'openapi/legacy.json' => self::fixture('swagger-2.0.json'),
            'openapi/orders.yaml' => self::fixture('openapi-3.0.yaml'),
        ]));
        $list = $this->stored($buildId, 'html/index.html');

        $this->assertTrue($two->openApiIndexGenerated);
        $this->assertStringContainsString('<a href="openapi/legacy/">Swagger 2.0 fixture</a>', $list);
        $this->assertStringContainsString('<a href="openapi/orders/">OpenAPI 3.0 fixture</a>', $list);
        $this->assertStringNotContainsString('loader.js', $list, 'a list renders nothing');
    }

    /**
     * 🛑 §8.8.2: a file DocUp writes is held to the same accounting as a file
     * the archive held. The bundle, its page and the root page are listed in
     * the manifest with their real digest and size, counted in the `html`
     * output and the build's total, counted against the stored-total cap,
     * stored, and counted as documents for §8.15.3's chrome coverage.
     *
     * RM-414: the ingestor's mutation job runs this file, and nothing else it
     * ran reached these lines.
     */
    public function test_the_files_docup_writes_are_counted_digested_capped_and_stored(): void
    {
        $result = $this->ingestor()->ingest($this->buildId, $this->tar('petstore', self::petstore()));
        $reference = $result->apiReferences[0];
        $generated = [$reference->bundlePath(), $reference->pagePath(), 'html/index.html'];

        $digests = [];

        foreach ($generated as $path) {
            $bytes = $this->stored($this->buildId, $path);
            $entry = $result->manifest->get($path);

            $this->assertNotNull($entry, "the manifest lists {$path}");
            $this->assertSame(hash('sha256', $bytes), $entry['sha256'], "{$path}'s digest is of its stored bytes");
            $this->assertSame(strlen($bytes), $entry['bytes'], "{$path}'s size is its stored size");
            $digests[] = $path.':'.$entry['sha256'];
        }

        $html = $result->output('html');
        $this->assertNotNull($html);
        $this->assertSame(3, $html->fileCount, 'the html output is exactly the three generated files');
        $this->assertSame(
            array_sum(array_map(fn (string $path): int => strlen($this->stored($this->buildId, $path)), $generated)),
            $html->totalBytes,
        );
        $this->assertSame(hash('sha256', implode("\n", $digests)), $html->contentSha256, 'over path:digest, in the order written');

        $sources = array_sum(array_map(strlen(...), self::petstore()));
        $this->assertSame($sources + $html->totalBytes, $result->totalBytes, 'the build total counts the generated bytes');
        $this->assertSame($result->manifest->totalBytes(), $result->totalBytes);

        $this->assertSame(2, $result->coverage->documents(), 'both generated pages are counted for chrome coverage');
        $this->assertSame(2, $result->coverage->injected());

        // The sources fit the cap; the sources and what DocUp writes do not.
        $capped = $this->ingestor($this->caps->with(totalBytes: $result->totalBytes - 1));
        $before = Storage::disk('artifacts')->allFiles();
        $rejected = $this->refusal($capped, $this->tar('capped', self::petstore()));

        $this->assertSame($before, Storage::disk('artifacts')->allFiles(), 'the sources written before the refusal are removed');

        $this->assertSame(RejectionCode::TotalSizeExceeded, $rejected->rejection);
        $this->assertSame("{$result->totalBytes} stored bytes exceeds ".($result->totalBytes - 1), $rejected->detail);

        $exact = Uuid::v7();
        $this->ingestor($this->caps->with(totalBytes: $result->totalBytes))
            ->ingest($exact, $this->tar('exact', self::petstore()));
        $this->assertSame($reference->bundle, $this->stored($exact, $reference->bundlePath()), 'a total exactly at the cap is accepted');
    }

    /** §8.23.10: tags, then operations by summary, each linking to its address. */
    public function test_each_reference_carries_its_nav_fragment(): void
    {
        $result = $this->ingestor()->ingest($this->buildId, $this->tar('nav', self::petstore()));

        $nav = NavFragment::normalise($result->apiReferences[0]->nav)->toArray()['nodes'];

        $this->assertSame('Petstore', $nav[0]['label']);
        $this->assertSame('openapi/petstore/', $nav[0]['href']);
        $this->assertSame('pets', $nav[0]['children'][0]['label']);
        $this->assertSame(
            ['List all pets', 'Create a pet', 'Info for a specific pet'],
            array_column($nav[0]['children'][0]['children'], 'label'),
        );
        $this->assertSame('openapi/petstore/#op/listPets', $nav[0]['children'][0]['children'][0]['href']);
    }

    public function test_a_refusal_names_its_identifier_in_the_message(): void
    {
        $rejected = new IngestRejected(RejectionCode::OpenApiRefRemote, 'openapi/api.yaml', '$ref at /paths/~1a names another host or scheme');

        $this->assertStringStartsWith('contract.openapi_ref_remote: ', $rejected->getMessage());
        $this->assertSame('contract', $rejected->rejection->failureClass());
    }

    /** @return array<string, string> the three-file 3.1 fixture, as an archive's entries */
    private static function petstore(): array
    {
        return [
            'openapi/petstore.yaml' => self::fixture('petstore/petstore.yaml'),
            'openapi/paths/pets.yaml' => self::fixture('petstore/paths/pets.yaml'),
            'openapi/schemas/pet.yaml' => self::fixture('petstore/schemas/pet.yaml'),
        ];
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/openapi/'.$name);
    }
}
