<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\PrivateFile;
use PHPUnit\Framework\TestCase;

/**
 * RM-156 (§15.2): a secret's file is private from the moment it exists.
 *
 * Each case runs under umask 0, the most permissive a process can inherit,
 * so a file left to the umask would come out 0666 and fail. Asserting the
 * mode only after the writer returns cannot tell a create-at-0600 from a
 * chmod-afterwards; asserting it on the handle before a byte is written can.
 */
final class PrivateFileTest extends TestCase
{
    private string $directory;

    private int $umask;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/docup-private-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700, true);
        $this->umask = umask(0);
    }

    protected function tearDown(): void
    {
        umask($this->umask);

        foreach ((array) scandir($this->directory) as $entry) {
            if (is_string($entry) && $entry !== '.' && $entry !== '..') {
                @unlink($this->directory.'/'.$entry);
            }
        }

        @rmdir($this->directory);

        parent::tearDown();
    }

    /** 🛑 The mode is 0600 on the handle, before anything is written. */
    public function test_the_file_is_private_before_a_byte_is_written(): void
    {
        $handle = PrivateFile::create($this->directory.'/secret');
        $stat = fstat($handle);
        fclose($handle);

        $this->assertIsArray($stat);
        $this->assertSame(0, $stat['size']);
        $this->assertSame('0600', sprintf('%04o', $stat['mode'] & 0o7777));
    }

    /** umask() is process-wide, so the narrowed one must not outlive the create. */
    public function test_the_process_umask_is_restored(): void
    {
        fclose(PrivateFile::create($this->directory.'/secret'));

        $this->assertSame(0, umask());
    }

    /**
     * 🛑 A dangling link reads as absent to file_exists(), and an ordinary
     * open would follow it and create the secret wherever it points.
     */
    public function test_a_link_at_the_path_is_refused_not_followed(): void
    {
        $elsewhere = $this->directory.'/attacker-chosen';
        symlink($elsewhere, $this->directory.'/secret');

        $this->assertRefused(fn () => PrivateFile::write($this->directory.'/secret', 'KEY=1'));
        $this->assertRefused(fn () => PrivateFile::create($this->directory.'/secret'));
        $this->assertFileDoesNotExist($elsewhere);
    }

    public function test_an_existing_file_is_refused_without_replace(): void
    {
        file_put_contents($this->directory.'/secret', 'old');

        $this->assertRefused(fn () => PrivateFile::write($this->directory.'/secret', 'new'));
        $this->assertSame('old', file_get_contents($this->directory.'/secret'));
    }

    public function test_a_written_file_holds_exactly_its_contents_at_0600(): void
    {
        PrivateFile::write($this->directory.'/secret', "KEY=1\n");

        $this->assertSame("KEY=1\n", file_get_contents($this->directory.'/secret'));
        $this->assertSame('0600', sprintf('%04o', (int) fileperms($this->directory.'/secret') & 0o7777));
    }

    /**
     * 🛑 A replace never writes into the old file. Anyone holding the old one
     * (here, a second hard link to it, standing for an open descriptor) keeps
     * the old bytes, whatever the old mode let them do.
     */
    public function test_a_replace_never_writes_into_the_old_file(): void
    {
        $path = $this->directory.'/secret';
        file_put_contents($path, 'old');
        chmod($path, 0o644);
        link($path, $this->directory.'/reader');

        PrivateFile::write($path, 'new', replace: true);

        $this->assertSame('new', file_get_contents($path));
        $this->assertSame('0600', sprintf('%04o', (int) fileperms($path) & 0o7777));
        $this->assertSame('old', file_get_contents($this->directory.'/reader'));
    }

    /** A replace swaps a link at the path for the file; the link's target is untouched. */
    public function test_a_replace_replaces_a_link_rather_than_following_it(): void
    {
        $elsewhere = $this->directory.'/attacker-chosen';
        file_put_contents($elsewhere, 'theirs');
        symlink($elsewhere, $this->directory.'/secret');

        PrivateFile::write($this->directory.'/secret', 'new', replace: true);

        $this->assertFalse(is_link($this->directory.'/secret'));
        $this->assertSame('new', file_get_contents($this->directory.'/secret'));
        $this->assertSame('theirs', file_get_contents($elsewhere));
    }

    /** A directory that refuses the create leaves nothing, and says so. */
    public function test_an_unwritable_directory_is_refused(): void
    {
        $this->assertRefused(fn () => PrivateFile::write($this->directory.'/absent/secret', 'KEY=1'));
    }

    /** No temporary file is left beside the target after a replace. */
    public function test_a_replace_leaves_nothing_behind(): void
    {
        file_put_contents($this->directory.'/secret', 'old');

        PrivateFile::write($this->directory.'/secret', 'new', replace: true);

        $this->assertSame(['secret'], array_values(array_diff((array) scandir($this->directory), ['.', '..'])));
    }

    /**
     * PHPUnit's own failures extend \RuntimeException, so a try/catch around
     * a fail() would swallow it; the refusal is recorded instead.
     */
    private function assertRefused(\Closure $attempt): void
    {
        $refused = false;

        try {
            $attempt();
        } catch (\RuntimeException) {
            $refused = true;
        }

        $this->assertTrue($refused, 'expected a refusal');
    }
}
