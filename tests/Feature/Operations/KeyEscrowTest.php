<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Operations\KeyFingerprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * `docup:keys:export` — §15.2's key-escrow path.
 *
 * §15.2 requires the path to exist and to be documented. These tests pin the
 * two properties that make it safe to have at all: it prints no key material
 * unless asked, and the file it writes is unreadable to other local accounts
 * from the moment it exists.
 */
final class KeyEscrowTest extends TestCase
{
    // Escrowing the keys writes an audit event (§8.22.4), which this rolls back.
    use DatabaseTransactions;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/docup-escrow-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        config(['docup.audit.key' => bin2hex(random_bytes(32))]);
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->directory.'/*') as $file) {
            if (is_string($file)) {
                unlink($file);
            }
        }

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }

        parent::tearDown();
    }

    /**
     * 🛑 Nothing secret reaches the terminal unless a path was asked for.
     *
     * Terminals scroll back, get screenshotted and end up in recordings of
     * incident calls. A key printed once is a key in three places by evening,
     * so the default output carries fingerprints and instructions only.
     */
    public function test_the_default_output_contains_no_key_material(): void
    {
        $appKey = (string) config('app.key');
        $auditKey = (string) config('docup.audit.key');

        Artisan::call('docup:keys:export');
        $output = Artisan::output();

        $this->assertStringNotContainsString($appKey, $output);
        $this->assertStringNotContainsString(substr($appKey, strlen('base64:')), $output);
        $this->assertStringNotContainsString($auditKey, $output);
        $this->assertStringContainsString('APP_KEY', $output);
        $this->assertStringContainsString('Nothing was written', $output);
    }

    /**
     * The fingerprints are the ones a backup manifest records.
     *
     * That is the whole use of them: an operator holding an escrow envelope
     * beside an archive can tell, before restoring, that the two belong to
     * each other.
     */
    public function test_the_fingerprints_match_a_backup_manifest(): void
    {
        Artisan::call('docup:keys:export', ['--json' => true]);

        /** @var array{fingerprints: array<string, string|null>, written_to: string|null} $report */
        $report = json_decode(Artisan::output(), true, 8, JSON_THROW_ON_ERROR);

        $this->assertSame(KeyFingerprint::current(), $report['fingerprints']);
        $this->assertNull($report['written_to']);
    }

    /**
     * 🛑 The escrow file is 0600 from the moment it exists.
     *
     * Created at that mode rather than chmodded afterwards: between an open()
     * at the default umask and a later chmod there is a window in which every
     * local account can read it, and on a host where that matters the window
     * is the only thing that matters.
     */
    public function test_the_escrow_file_is_written_unreadable_to_anyone_else(): void
    {
        $path = $this->directory.'/keys.env';

        $this->assertSame(0, Artisan::call('docup:keys:export', ['--out' => $path]));

        $this->assertFileExists($path);
        $this->assertSame('0600', substr(sprintf('%o', (int) fileperms($path)), -4));

        $contents = (string) file_get_contents($path);

        $this->assertStringContainsString('APP_KEY='.config('app.key'), $contents);
        $this->assertStringContainsString('DOCUP_AUDIT_KEY='.config('docup.audit.key'), $contents);
        $this->assertStringContainsString('docup.keys/1', $contents);
    }

    /**
     * Every fingerprint in the file matches its key.
     *
     * The file is read during an incident, often years later and often beside
     * an archive from a different installation. A fingerprint comment that did
     * not match the value beneath it would be worse than none at all.
     */
    public function test_each_key_in_the_file_is_labelled_with_its_own_fingerprint(): void
    {
        $path = $this->directory.'/keys.env';
        Artisan::call('docup:keys:export', ['--out' => $path]);

        $contents = (string) file_get_contents($path);

        foreach (KeyFingerprint::current() as $variable => $fingerprint) {
            if ($fingerprint === null) {
                continue;
            }

            $this->assertStringContainsString('# fingerprint: '.$fingerprint, $contents, $variable.' is unlabelled');
        }
    }

    /**
     * 🛑 An existing escrow file is never silently replaced.
     *
     * The file on disk may be the only copy of a key this installation no
     * longer has in its environment — a previous key kept for a rotation that
     * has not finished. Overwriting it on a re-run would destroy exactly the
     * material the command exists to preserve.
     */
    public function test_an_existing_escrow_file_is_not_overwritten(): void
    {
        $path = $this->directory.'/keys.env';
        file_put_contents($path, 'APP_KEY=the-only-copy');

        $this->assertSame(1, Artisan::call('docup:keys:export', ['--out' => $path]));
        $this->assertSame('APP_KEY=the-only-copy', file_get_contents($path));
        $this->assertStringContainsString('Refusing to overwrite', Artisan::output());

        $this->assertSame(0, Artisan::call('docup:keys:export', ['--out' => $path, '--force' => true]));
        $this->assertStringNotContainsString('the-only-copy', (string) file_get_contents($path));
    }

    /**
     * 🛑 RM-156: a link planted at --out is refused, not followed.
     *
     * A dangling link reads as absent to file_exists(), so the old open()
     * followed it and wrote every operator-held key wherever it pointed.
     */
    public function test_a_link_at_the_escrow_path_is_refused_not_followed(): void
    {
        $elsewhere = $this->directory.'/attacker-chosen';
        symlink($elsewhere, $this->directory.'/keys.env');

        $this->assertSame(1, Artisan::call('docup:keys:export', ['--out' => $this->directory.'/keys.env']));
        $this->assertFileDoesNotExist($elsewhere);
    }

    /**
     * 🛑 RM-156: --force writes a new file at 0600 and renames it over the
     * old one, so nothing holding the old file (a second hard link here,
     * standing for an open descriptor taken while it was 0644) ever receives
     * the new keys.
     */
    public function test_a_forced_export_never_writes_into_the_old_file(): void
    {
        $path = $this->directory.'/keys.env';
        file_put_contents($path, 'APP_KEY=old');
        chmod($path, 0o644);
        link($path, $this->directory.'/reader');

        $this->assertSame(0, Artisan::call('docup:keys:export', ['--out' => $path, '--force' => true]));

        $this->assertSame('0600', substr(sprintf('%o', (int) fileperms($path)), -4));
        $this->assertStringContainsString('APP_KEY='.config('app.key'), (string) file_get_contents($path));
        $this->assertSame('APP_KEY=old', file_get_contents($this->directory.'/reader'));
    }
}
