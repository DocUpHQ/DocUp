<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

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
 * Reads are not policed here: the MCP namespace and `/_/md/` are the readers
 * §8.24.6 names, and their own architecture test holds them to that.
 */
final class KnowledgeArchitectureTest extends TestCase
{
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
