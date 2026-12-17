<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Operations;

use App\Credentials\EnvelopeCipher;
use App\Operations\Exceptions\UnreadableStoredFormat;
use App\Operations\StoredFormats;
use App\Portability\BundleFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * §15.3's dual-read window: an upgrade can be undone, because the release gone
 * back to already reads what the newer one wrote.
 */
final class StoredFormatsTest extends TestCase
{
    /**
     * 🛑 §15.3: a format nobody registered is a format nobody checked.
     *
     * Read from the source, so a name added anywhere under `app/` or in a
     * toolchain is found without anyone remembering this test.
     */
    public function test_every_format_the_code_names_is_registered_at_the_version_it_writes(): void
    {
        $found = self::identifiersIn(dirname(__DIR__, 3));

        $this->assertContains('file-manifest/1', $found, 'the scan finds a format that is known to exist');
        $this->assertContains('nav-fragment/1', $found);

        $unregistered = array_values(array_filter($found, static function (string $identifier): bool {
            [$name, $version] = explode('/', $identifier);

            return ! isset(StoredFormats::NEVER_READ_BACK[$name])
                && StoredFormats::written($name) !== (int) $version;
        }));

        $this->assertSame([], $unregistered, 'declare it in StoredFormats::ENTRIES, two minors before anything writes it (§15.3)');
    }

    /** The other half: an entry for a format the code no longer names describes nothing. */
    public function test_every_registered_format_is_still_named_by_the_code(): void
    {
        $named = array_map(
            static fn (string $identifier): string => explode('/', $identifier)[0],
            self::identifiersIn(dirname(__DIR__, 3)),
        );

        $registered = [...array_keys(StoredFormats::ENTRIES), ...array_keys(StoredFormats::NEVER_READ_BACK)];

        $this->assertSame(
            ['credential-envelope', 'export-bundle'],
            array_values(array_diff($registered, $named)),
            'these two carry a bare number, and the next test holds them',
        );
    }

    public function test_the_two_formats_with_a_bare_number_are_registered_at_it(): void
    {
        $this->assertSame(EnvelopeCipher::VERSION, StoredFormats::written('credential-envelope'));
        $this->assertSame((int) BundleFormat::VERSION, StoredFormats::written('export-bundle'));
    }

    public function test_the_register_itself_has_no_problems(): void
    {
        $this->assertSame([], StoredFormats::audit());
    }

    /**
     * @param  array<int, array{read_from: string, written_from: string|null, written_until: string|null, read_until: string|null}>  $versions
     */
    #[DataProvider('histories')]
    public function test_a_format_changes_over_two_supported_jumps(array $versions, ?string $problem): void
    {
        $problems = StoredFormats::assess('example', $versions);

        if ($problem === null) {
            $this->assertSame([], $problems);

            return;
        }

        $this->assertCount(1, $problems);
        $this->assertStringContainsString($problem, $problems[0]);
    }

    /**
     * @return iterable<string, array{array<int, array{read_from: string, written_from: string|null, written_until: string|null, read_until: string|null}>, string|null}>
     */
    public static function histories(): iterable
    {
        $old = self::entry('1.0.0', '1.0.0', '1.5.0');

        yield 'written two minors after it was first read' => [
            [1 => $old, 2 => self::entry('1.4.0', '1.6.0')], null,
        ];
        yield 'written in the release that first reads it' => [
            [1 => $old, 2 => self::entry('1.6.0', '1.6.0')], 'example/2 is written from 1.6.0 and first read in 1.6.0',
        ];
        yield 'written one minor later, which a two-minor jump crosses' => [
            [1 => $old, 2 => self::entry('1.5.0', '1.6.0')], 'example/2 is written from 1.6.0 and first read in 1.5.0',
        ];
        yield 'written before it was read' => [
            [1 => $old, 2 => self::entry('1.6.0', '1.4.0')], 'example/2 is written from 1.4.0 and first read in 1.6.0',
        ];
        yield 'written in the next major' => [
            [1 => $old, 2 => self::entry('1.6.0', '2.0.0')], null,
        ];
        yield 'written in the major before the one that reads it' => [
            [1 => $old, 2 => self::entry('2.0.0', '1.6.0')], 'example/2 is written from 1.6.0 and first read in 2.0.0',
        ];
        yield 'a version that arrived with the format' => [
            [1 => self::entry('1.0.0', null), 2 => self::entry('1.0.0', '1.0.0')], null,
        ];
        yield 'dropped two minors after it was last written' => [
            [1 => self::entry('1.0.0', '1.0.0', '1.5.0', '1.7.0'), 2 => self::entry('1.4.0', '1.6.0')], null,
        ];
        yield 'dropped one minor after it was last written' => [
            [1 => self::entry('1.0.0', '1.0.0', '1.5.0', '1.6.0'), 2 => self::entry('1.4.0', '1.6.0')],
            'example/1 stops being read in 1.6.0, but it was written until 1.5.0',
        ];
        yield 'dropped while it is still written' => [
            [1 => self::entry('1.0.0', '1.0.0', null, '1.6.0')], 'example/1 stops being read in 1.6.0, but it is still written',
        ];
        yield 'two versions written at once' => [
            [1 => self::entry('1.0.0', '1.0.0'), 2 => self::entry('1.4.0', '1.6.0')], 'example has 2 versions being written',
        ];
        yield 'nothing written' => [
            [1 => $old], 'example has 0 versions being written',
        ];
        yield 'a release that is not one' => [
            [1 => self::entry('1.0.0', '1.0.0'), 2 => self::entry('soon', null)], 'example/2: read_from is not a semver triple',
        ];
    }

    /** 🛑 §15.3: what the register does not list is refused, and the message gives the way out. */
    public function test_a_format_this_release_does_not_read_is_refused(): void
    {
        StoredFormats::assertReadable('version-manifest', ['schema' => 'docup.version-manifest/1']);
        StoredFormats::assertReadable('version-manifest', ['schema' => 'docup.version-manifest/2']);
        StoredFormats::assertReadable('version-manifest', ['mounts' => []]);

        foreach (['docup.version-manifest/3', 'docup.version-nav/1', 2, null] as $unknown) {
            try {
                StoredFormats::assertReadable('version-manifest', ['schema' => $unknown]);
                $this->fail('read as a version manifest: '.var_export($unknown, true));
            } catch (UnreadableStoredFormat $refused) {
                $this->assertStringContainsString('run that release again', $refused->getMessage());
            }
        }

        $this->assertSame(['docup.version-manifest/1', 'docup.version-manifest/2'], StoredFormats::readable('version-manifest'));
        $this->assertSame([], StoredFormats::readable('no-such-format'));
        $this->assertNull(StoredFormats::written('no-such-format'));
    }

    /**
     * @return array{read_from: string, written_from: string|null, written_until: string|null, read_until: string|null}
     */
    private static function entry(string $read, ?string $written, ?string $writtenUntil = null, ?string $readUntil = null): array
    {
        return [
            'read_from' => $read,
            'written_from' => $written,
            'written_until' => $writtenUntil,
            'read_until' => $readUntil,
        ];
    }

    /**
     * Every `docup.<name>/<version>` a string in the product spells.
     *
     * Quoted or opening a comment line of a written file, so a docblock that
     * mentions an old version is not taken for code that writes it.
     *
     * @return list<string> such as `file-manifest/1`
     */
    private static function identifiersIn(string $root): array
    {
        $found = [];

        foreach (['app', 'resources/toolchains'] as $directory) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root.'/'.$directory, \FilesystemIterator::SKIP_DOTS),
            );

            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo && in_array($file->getExtension(), ['php', 'yaml'], true)) {
                    preg_match_all('~[\'"]docup\.([a-z-]+/\d+)[\'"]~', (string) file_get_contents($file->getPathname()), $matches);
                    array_push($found, ...$matches[1]);
                }
            }
        }

        $found = array_values(array_unique($found));
        sort($found);

        return $found;
    }
}
