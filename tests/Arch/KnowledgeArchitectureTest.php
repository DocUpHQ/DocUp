<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use App\Knowledge\KnowledgePages;
use App\Knowledge\KnowledgeSections;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.24.9 and §8.24.6: knowledge text comes from one extraction, written in
 * one place.
 *
 * Every byte an agent reads was put in `knowledge_sections` at ingest, by the
 * extraction that feeds search, with invisible code points already removed.
 * A second writer — an import, a "quick fix" from a console command, a
 * controller that patches a row — would be text that never went through that
 * cleaning and is served to agents as if it had. So the source is read, and
 * any write to the table outside {@see KnowledgeSections} fails the build.
 *
 * Reads are policed too: §8.24.6 names the two places PHP serves the text
 * from, and the second test below holds the source to that list.
 */
final class KnowledgeArchitectureTest extends TestCase
{
    /** §8.24.16's controller, one of §8.24.6's two places. */
    private const string MARKDOWN = 'app/Http/Controllers/Serving/MarkdownController.php';

    /** Query-builder calls that change rows. */
    private const string WRITE_CALL = '/->\s*(insert|insertOrIgnore|insertUsing|insertGetId|upsert|update|updateOrInsert|increment|decrement|delete|truncate)\s*\(/i';

    public function test_only_the_knowledge_store_writes_knowledge_sections(): void
    {
        $writers = [];

        foreach ($this->appFiles() as $path) {
            $source = (string) file_get_contents($path);

            // Each statement that names the table through the query builder.
            preg_match_all("/table\\(\\s*['\"]knowledge_sections['\"]\\s*\\)[^;]*;/s", $source, $statements);

            foreach ($statements[0] as $statement) {
                if (preg_match(self::WRITE_CALL, $statement) === 1) {
                    $writers[] = $this->relative($path);
                }
            }

            // And raw SQL, which the builder pattern above would not see.
            if (preg_match('/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE(\s+TABLE)?)\s+`?knowledge_sections`?/i', $source) === 1) {
                $writers[] = $this->relative($path);
            }
        }

        $this->assertSame(
            ['app/Knowledge/KnowledgeSections.php'],
            array_values(array_unique($writers)),
            'knowledge_sections has one writer: anything else bypasses §8.24.9\'s cleaning',
        );
    }

    public function test_the_store_is_the_class_the_indexer_and_the_sweep_use(): void
    {
        foreach (['app/Search/Indexer.php', 'app/Search/SearchRetention.php'] as $file) {
            $this->assertStringContainsString(
                'use '.KnowledgeSections::class.';',
                (string) file_get_contents(dirname(__DIR__, 2).'/'.$file),
                $file.' writes or sweeps knowledge through the store',
            );
        }
    }

    /**
     * 🛑 §8.24.6: "PHP serves it in exactly two places, the MCP namespace and
     * the `/_/md/` controller (§8.24.16), and neither reads the artifact store
     * at request time."
     *
     * Read three ways. Only the knowledge classes name the table. Only the two
     * serving places, and the generator of `llms-full.txt` at publish, take
     * text from {@see KnowledgePages}; the document proxy may ask whether a
     * page has any, for its alternate link, and nothing more. And neither
     * serving place names anything that reads a build's bytes.
     */
    public function test_knowledge_text_is_served_from_the_database_in_two_places_only(): void
    {
        $tableReaders = [];
        $textReaders = [];
        $artifactReaders = [];

        foreach ($this->appFiles() as $path) {
            $file = $this->relative($path);
            $source = (string) file_get_contents($path);

            // Quoted, as code names a table; a comment names it in backticks.
            if (preg_match("/['\"]knowledge_sections['\"]/", $source) === 1 && ! str_starts_with($file, 'app/Knowledge/')) {
                $tableReaders[] = $file;
            }

            if (str_contains($source, 'KnowledgePages') && ! str_starts_with($file, 'app/Knowledge/')) {
                $textReaders[$file] = preg_match('/->(page|pages)\(/', $source) === 1;
            }

            if (($file === self::MARKDOWN || str_starts_with($file, 'app/Mcp/'))
                && preg_match('/ArtifactStore|ArtifactHandoff|BuildFiles|Storage::disk|->raw\(|file_get_contents|fopen\(/', $source) === 1) {
                $artifactReaders[] = $file;
            }
        }

        $this->assertSame([], $tableReaders, 'knowledge_sections is read through App\\Knowledge and nowhere else');

        foreach ($textReaders as $file => $readsText) {
            if (! $readsText) {
                continue;
            }

            $this->assertTrue(
                in_array($file, [self::MARKDOWN, 'app/Seo/GeneratedArtifacts.php'], true) || str_starts_with($file, 'app/Mcp/'),
                $file.' takes knowledge text; §8.24.6 names /_/md/ and the MCP namespace (and llms-full.txt is written at publish)',
            );
        }

        $this->assertArrayHasKey(self::MARKDOWN, $textReaders, 'the controller is where /_/md/ reads its text');
        $this->assertFalse($textReaders['app/Http/Controllers/Serving/DocumentController.php'] ?? false, 'the page only asks whether Markdown exists');
        $this->assertSame([], $artifactReaders, 'neither serving place reads a build');
    }

    /** @return list<string> */
    private function appFiles(): array
    {
        $files = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app')) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    private function relative(string $path): string
    {
        return str_replace('\\', '/', substr($path, strlen(dirname(__DIR__, 2)) + 1));
    }
}
