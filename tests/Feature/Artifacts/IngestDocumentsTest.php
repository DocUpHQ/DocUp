<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Artifacts;

use App\Artifacts\ArtifactOutput;
use App\Artifacts\ChromeInjector;
use App\Artifacts\IngestResult;
use App\Artifacts\RejectionCode;
use App\Support\Uuid;
use Tests\Support\IngestsArchives;
use Tests\TestCase;

/**
 * What the ingest makes of the documents in a tree: the chrome injected or
 * not and why (§8.15.1, §8.15.4), pre-compressed pages (§8.15.10), the 404
 * page's root-absolute scan (§8.11.5), the single-file leaves (§8.4.5,
 * §8.7.6), and the per-format outputs a build records.
 */
final class IngestDocumentsTest extends TestCase
{
    use IngestsArchives;

    private const PAGE = "<!doctype html><html><head><title>ok</title></head><body>ok</body></html>\n";

    private const ROOTED = "<!doctype html><html><head></head><body><a href=\"/docs/\">home</a></body></html>\n";

    private const RELATIVE = "<!doctype html><html><head></head><body><a href=\"index.html\">home</a></body></html>\n";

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

    public function test_only_the_not_found_page_is_scanned_for_root_absolute_references(): void
    {
        $cases = [
            'a rooted 404' => [['html/index.html' => self::RELATIVE, 'html/404.html' => self::ROOTED], true],
            'a relative 404 beside a rooted page' => [['html/index.html' => self::ROOTED, 'html/404.html' => self::RELATIVE], false],
            'no 404 at all' => [['html/index.html' => self::ROOTED], null],
        ];

        foreach ($cases as $case => [$files, $expected]) {
            $result = $this->ingestor()->ingest(Uuid::v7(), $this->tar(md5($case), $files));

            $this->assertSame($expected, $result->notFoundRootAbsolute, $case);
        }
    }

    public function test_a_not_found_page_is_scanned_to_the_cap_and_not_past_it(): void
    {
        $cap = 2 * 1024 * 1024;
        $open = '<!doctype html><html><head></head><body>';

        // At the cap, the reference is the page's last byte: only a scan of
        // every byte finds it.
        $atCap = $open.str_repeat('x', $cap - strlen($open) - strlen('<a href=/')).'<a href=/';

        // Past it, the page is not read, so not even a reference in its first
        // bytes is found: the answer is "not known", not "no".
        $pastCap = $open.'<a href=/>'.str_repeat('x', $cap + 1 - strlen($open) - strlen('<a href=/>'));

        $this->assertSame([$cap, $cap + 1], [strlen($atCap), strlen($pastCap)]);

        $scanned = $this->ingestor()->ingest(Uuid::v7(), $this->tar('at-cap', ['html/index.html' => self::RELATIVE, 'html/404.html' => $atCap]));
        $this->assertTrue($scanned->notFoundRootAbsolute);

        $unscanned = $this->ingestor()->ingest(Uuid::v7(), $this->tar('past-cap', ['html/index.html' => self::RELATIVE, 'html/404.html' => $pastCap]));
        $this->assertNull($unscanned->notFoundRootAbsolute);
    }

    public function test_a_document_past_the_injection_cap_is_stored_as_supplied(): void
    {
        // A numeric string, which is how an environment variable arrives.
        config(['artifacts.chrome.max_html_bytes' => '128']);

        $at = self::page(128);
        $over = self::page(129);

        $result = $this->ingestor()->ingest($this->buildId, $this->tar('injectable', [
            'html/index.html' => $at,
            'html/big.html' => $over,
        ]));

        // The cap is the ingestor's own: the injector here would take a page
        // of four mebibytes, so an oversized page that reached it would be
        // injected.
        $this->assertSame(['refused_too_large' => 1, 'injected' => 1], $result->coverage->toArray()['outcomes']);
        $this->assertSame(2, $result->coverage->documents());

        $big = $result->manifest->get('html/big.html');

        $this->assertNotNull($big);
        $this->assertSame($over, $this->stored($this->buildId, 'html/big.html'));
        $this->assertSame(hash('sha256', $over), $big['sha256']);
        $this->assertSame(129, $big['bytes']);
        $this->assertNotSame($at, $this->stored($this->buildId, 'html/index.html'));
    }

    public function test_the_injection_cap_is_four_mebibytes_when_none_is_configured(): void
    {
        config(['artifacts.chrome.max_html_bytes' => null]);

        $cap = 4 * 1024 * 1024;

        // An injector that would take more, so the ingestor's own cap is the
        // one that decides.
        $result = $this->ingestor(chrome: new ChromeInjector(2 * $cap))->ingest($this->buildId, $this->tar('default-cap', [
            'html/index.html' => self::page($cap),
            'html/big.html' => self::page($cap + 1),
        ]));

        $this->assertSame(['refused_too_large' => 1, 'injected' => 1], $result->coverage->toArray()['outcomes']);
    }

    public function test_a_compressed_document_is_injected_and_recompressed(): void
    {
        $guide = "<!doctype html><html><head></head><body><a href=\"/_/x/api/reference.html\">api</a></body></html>\n";
        $upper = "<!doctype html><html><head></head><body>upper</body></html>\n";
        $buildIdText = Uuid::toText($this->buildId);

        $result = $this->ingestor()->ingest($this->buildId, $this->tar('compressed', [
            'html/index.html' => self::PAGE,
            // `.htm.gz`: the extension under `.gz` is one the injector handles.
            'html/guide.htm.gz' => (string) gzencode($guide, 6),
            // Extensions are compared without regard to case.
            'html/upper.HTML.GZ' => (string) gzencode($upper, 6),
            // A sidecar of another encoding is not a document, whatever it
            // was compressed from.
            'html/notes.html.br' => 'not gzip, and not a document',
        ]));

        // Recompressed at level 9, whatever level it arrived at.
        $this->assertSame(gzencode($this->chrome->inject($guide, $buildIdText)->bytes, 9), $this->stored($this->buildId, 'html/guide.htm.gz'));
        $this->assertSame(gzencode($this->chrome->inject($upper, $buildIdText)->bytes, 9), $this->stored($this->buildId, 'html/upper.HTML.GZ'));
        $this->assertSame('not gzip, and not a document', $this->stored($this->buildId, 'html/notes.html.br'));

        $this->assertSame(3, $result->coverage->documents());
        $this->assertSame(3, $result->coverage->injected());

        // §8.7.16's references are read from inside the compressed page too.
        $this->assertSame(
            [['component' => 'api', 'path' => 'reference.html', 'source' => 'guide.htm.gz']],
            $result->references->toArray()['references'],
        );
    }

    public function test_a_nav_file_is_stored_at_the_one_nav_path(): void
    {
        $result = $this->ingestor()->ingest($this->buildId, $this->tar('nav', [
            'html/index.html' => self::PAGE,
            'nav/navigation.json' => '{"items":[]}',
        ]));

        $this->assertSame(['html/index.html', 'nav/nav.json'], $result->manifest->paths());
        $this->assertSame('{"items":[]}', $this->stored($this->buildId, 'nav/nav.json'));
    }

    public function test_two_nav_files_are_refused(): void
    {
        $rejection = $this->refusal($this->ingestor(), $this->tar('two-navs', [
            'html/index.html' => self::PAGE,
            'nav/a.json' => '{}',
            'nav/b.json' => '{}',
        ]));

        $this->assertSame(RejectionCode::MultipleNavFiles, $rejection->rejection);
        $this->assertSame('found 2 files', $rejection->detail);
    }

    public function test_a_tree_digests_alike_whatever_order_its_archive_lists_it_in(): void
    {
        // Nothing injected: injection writes the build id into every page,
        // and two builds are needed to compare.
        config(['artifacts.chrome.max_html_bytes' => 0]);

        $files = [
            'html/index.html' => self::PAGE,
            'html/guide.html' => "<p>guide</p>\n",
            'html/assets/site.css' => "body{color:#222}\n",
        ];

        $forward = $this->ingestor()->ingest(Uuid::v7(), $this->tar('forward', $files));
        $reversed = $this->ingestor()->ingest(Uuid::v7(), $this->tar('reversed', array_reverse($files, true)));

        $this->assertSame(self::outputOf($forward, 'html')->contentSha256, self::outputOf($reversed, 'html')->contentSha256);
        $this->assertSame($forward->contentSha256, $reversed->contentSha256);
    }

    public function test_each_format_output_counts_and_digests_its_own_files(): void
    {
        $result = $this->ingestor()->ingest($this->buildId, $this->tar('formats', [
            'html/index.html' => self::PAGE,
            'html/guide.html' => "<p>guide</p>\n",
            'pdf/docs.pdf' => "%PDF-1.7\n",
        ]));

        // Each output's digest is over `path:sha256` lines in path order, so
        // it changes when any file in the format does and only then.
        foreach (['html' => ['html/guide.html', 'html/index.html'], 'pdf' => ['pdf/document.pdf']] as $format => $paths) {
            $output = self::outputOf($result, $format);
            $bytes = 0;
            $lines = [];

            foreach ($paths as $path) {
                $file = $result->manifest->get($path);
                $this->assertNotNull($file, $path);
                $bytes += $file['bytes'];
                $lines[] = $path.':'.$file['sha256'];
            }

            $this->assertSame(count($paths), $output->fileCount, $format);
            $this->assertSame($bytes, $output->totalBytes, $format);
            $this->assertSame(hash('sha256', implode("\n", $lines)), $output->contentSha256, $format);
        }
    }

    /** A document of exactly `$bytes` bytes with a head to inject into. */
    private static function page(int $bytes): string
    {
        $open = '<!doctype html><html><head></head><body>';
        $close = '</body></html>';

        return $open.str_repeat('x', $bytes - strlen($open) - strlen($close)).$close;
    }

    private static function outputOf(IngestResult $result, string $format): ArtifactOutput
    {
        $output = $result->output($format);

        if ($output === null) {
            self::fail("No {$format} output was recorded.");
        }

        return $output;
    }
}
