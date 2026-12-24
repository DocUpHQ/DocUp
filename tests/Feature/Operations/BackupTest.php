<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Operations\Backup;
use App\Operations\BackupItem;
use App\Operations\BackupKind;
use App\Operations\DatabaseDump;
use App\Operations\FileDate;
use App\Operations\KeyFingerprint;
use App\Operations\Restore;
use App\Support\Uuid;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\HardenedPrincipal;
use Tests\TestCase;

/**
 * `docup:backup` and `docup:restore`'s pre-flight (§15.2).
 *
 * 🛑 The artifact disks are redirected into a temporary directory for every
 * test here. Without that, each test copies the real artifact tree — 12,450
 * files and a gigabyte on this machine, more on a real installation — and a
 * test suite that takes a gigabyte of disk per case is a test suite somebody
 * switches off.
 *
 * The full round trip (dump, drop, restore, compare) is deliberately NOT here:
 * it drops tables, and a test that drops the schema it is running inside
 * cannot also be isolated by a transaction. §15.2 asks for exactly that proof
 * as a CI job — "a backup nobody has restored is not a backup" — so it lives in
 * the restore drill workflow, against a scratch schema, running these same two
 * commands rather than a double. `DumpRoundTripTest` covers the statement-level
 * hazards here.
 */
final class BackupTest extends TestCase
{
    use DatabaseTransactions;
    use HardenedPrincipal;

    private string $temporary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporary = sys_get_temp_dir().'/docup-backup-'.bin2hex(random_bytes(6));

        mkdir($this->temporary.'/artifacts-live/project/en/latest', 0o755, true);
        mkdir($this->temporary.'/theme-live', 0o755, true);

        file_put_contents($this->temporary.'/artifacts-live/project/en/latest/index.html', '<h1>built</h1>');
        file_put_contents($this->temporary.'/theme-live/logo.svg', '<svg/>');

        config()->set('filesystems.disks.artifacts.root', $this->temporary.'/artifacts-live');
        config()->set('filesystems.disks.theme-assets.root', $this->temporary.'/theme-live');
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->temporary);
        $this->dropHardenedPrincipal();

        parent::tearDown();
    }

    /** The manifest is the record of what §15.2's set contained this run. */
    public function test_a_backup_records_every_member_of_the_set(): void
    {
        $manifest = $this->backup($this->temporary.'/out');

        /** @var array<string, array<string, mixed>> $items */
        $items = $manifest['items'];

        foreach (BackupItem::cases() as $item) {
            $this->assertArrayHasKey($item->value, $items, $item->value.' is missing from the manifest');
            $this->assertSame($item->kind()->value, $items[$item->value]['kind']);
        }

        $this->assertSame(Backup::FORMAT, $manifest['format']);
        $this->assertFileExists($this->temporary.'/out/'.Backup::MANIFEST);
    }

    /** 🛑 Artifacts and theme assets are copied byte for byte. */
    public function test_the_copied_members_arrive_in_the_archive(): void
    {
        $this->backup($this->temporary.'/out');

        $copied = $this->temporary.'/out/artifacts/project/en/latest/index.html';

        $this->assertFileExists($copied);
        $this->assertSame('<h1>built</h1>', (string) file_get_contents($copied));
        $this->assertSame(
            hash_file('sha256', $this->temporary.'/artifacts-live/project/en/latest/index.html'),
            hash_file('sha256', $copied),
        );
        $this->assertFileExists($this->temporary.'/out/theme-assets/logo.svg');
    }

    /**
     * 🛑 RM-665 (§15.2): the database is dumped before the files are copied,
     * so a build published while the backup runs is in the copy if its rows
     * are in the dump. Here a file lands while the dump runs; the files were
     * copied first, so it was missed, and its build restored as a 404.
     */
    public function test_a_file_written_while_the_database_is_dumped_is_in_the_copy(): void
    {
        $landed = false;

        DB::listen(function (QueryExecuted $query) use (&$landed): void {
            if (! $landed && str_starts_with($query->sql, 'SHOW CREATE TABLE')) {
                $landed = true;
                file_put_contents($this->temporary.'/artifacts-live/project/en/latest/published-meanwhile.html', '<h1>late</h1>');
            }
        });

        $this->backup($this->temporary.'/out');

        $this->assertTrue($landed, 'the dump ran no SHOW CREATE TABLE, so this proves nothing');
        $this->assertFileExists($this->temporary.'/out/artifacts/project/en/latest/published-meanwhile.html', '🛑 the files were copied before the database was dumped');
    }

    /**
     * 🛑 RM-666 (§15.2): with no transaction open, the dump reads every table
     * from one consistent, read-only snapshot. Each table was read in its own
     * statement, so a publish between two of them left dangling rows.
     */
    public function test_the_dump_reads_one_snapshot_when_no_transaction_is_open(): void
    {
        $level = DB::transactionLevel();
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        // The test's own transaction stands in for a caller's: unwound here
        // and restored after, so the dump sees what production sees.
        for ($i = 0; $i < $level; $i++) {
            DB::rollBack();
        }

        try {
            $handle = fopen('php://memory', 'w+b');
            $this->assertIsResource($handle);
            app(DatabaseDump::class)->writeTo($handle, []);
            fclose($handle);
        } finally {
            for ($i = 0; $i < $level; $i++) {
                DB::beginTransaction();
            }
        }

        $this->assertSame('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY', $statements[1] ?? null, '🛑 the dump does not read one snapshot');
        $this->assertSame('COMMIT', end($statements));
    }

    /**
     * 🛑 §8.9.12 (RM-47): a file's date survives the backup AND the restore.
     *
     * The web server's `Last-Modified` and `ETag` come from that date. A copy
     * stamped with today's tells every browser and CDN that every page has
     * changed. Both copies are checked, because either one alone loses it.
     */
    public function test_a_files_date_survives_the_backup_and_the_restore(): void
    {
        $live = $this->temporary.'/artifacts-live/project/en/latest/index.html';
        $built = (int) strtotime('2026-03-04 05:06:07 UTC');
        touch($live, $built);

        $this->backup($this->temporary.'/out');

        $this->assertSame($built, filemtime($this->temporary.'/out/artifacts/project/en/latest/index.html'));

        unlink($live);
        $restored = (new \ReflectionMethod(Restore::class, 'restoreDisk'))
            ->invoke(app(Restore::class), BackupItem::Artifacts, 'artifacts', $this->temporary.'/out');

        $this->assertSame(1, $restored);
        clearstatcache();
        $this->assertSame($built, filemtime($live));
    }

    /**
     * 🛑 §8.9.8: a link in a backup is refused, not copied. Followed, a link
     * to a file put what it pointed at into the tree the default edge serves
     * (RM-778, B43-7).
     */
    public function test_a_symbolic_link_in_a_backup_is_refused(): void
    {
        $this->backup($this->temporary.'/out');
        symlink('/etc/hostname', $this->temporary.'/out/artifacts/project/en/latest/leak.html');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('symbolic link');

        (new \ReflectionMethod(Restore::class, 'restoreDisk'))
            ->invoke(app(Restore::class), BackupItem::Artifacts, 'artifacts', $this->temporary.'/out');
    }

    /** An archive that cannot keep the date is refused, not reported as complete. */
    public function test_a_copy_whose_date_cannot_be_kept_is_an_error(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('its date could not be kept');

        $original = new \SplFileInfo($this->temporary.'/theme-live/logo.svg');
        @FileDate::keep($original, $this->temporary.'/no-such-directory/logo.svg');
    }

    /**
     * 🛑 The dump is its owner's alone, in a destination the operator made.
     * In a 0755 directory it was written 0644, password hashes and sealed
     * secrets readable by every account on the host (RM-803, B31-8).
     */
    public function test_the_dump_is_private_in_a_destination_made_beforehand(): void
    {
        mkdir($this->temporary.'/made', 0o755);
        chmod($this->temporary.'/made', 0o755);

        $this->backup($this->temporary.'/made');

        clearstatcache();
        $this->assertSame(0o600, fileperms($this->temporary.'/made/database.sql') & 0o777);
        $this->assertSame(0o600, fileperms($this->temporary.'/made/manifest.json') & 0o777);
    }

    /**
     * 🛑 An empty artifact disk fails the backup when the database names
     * outputs. A volume that did not mount gave a backup of no files that
     * exited 0 (RM-803, B31-9).
     */
    public function test_an_empty_artifact_disk_with_published_outputs_fails(): void
    {
        mkdir($this->temporary.'/unmounted');
        config()->set('filesystems.disks.artifacts.root', $this->temporary.'/unmounted');

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            DB::table('build_outputs')->insert([
                'id' => Uuid::v7(),
                'organisation_id' => Uuid::v7(),
                'build_id' => Uuid::v7(),
                'format' => 'html',
                'storage_key' => 'builds/x',
            ]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is the volume mounted');

        $this->backup($this->temporary.'/out');
    }

    /** 🛑 A derivable member is named as absent, with the reason, not omitted. */
    public function test_a_derivable_member_is_named_as_absent(): void
    {
        $manifest = $this->backup($this->temporary.'/out');

        /** @var array<string, array<string, mixed>> $items */
        $items = $manifest['items'];
        $search = $items[BackupItem::SearchIndex->value];

        $this->assertSame(BackupKind::Derivable->value, $search['kind']);
        // The command it names exists (RM-803, B31-7: it named docup:search:index).
        preg_match('/(docup:[a-z:-]+)/', (string) $search['reason'], $named);
        $command = $named[1] ?? null;
        $this->assertIsString($command, 'the reason names no command');
        $this->assertArrayHasKey($command, Artisan::all(), 'the reason names a command that does not exist');
        $this->assertDirectoryDoesNotExist($this->temporary.'/out/search_index');
    }

    /**
     * 🛑 A backup is never merged into another.
     *
     * Two backups in one directory produce one manifest describing part of
     * each, and the artifact trees interleave by path, so the result restores
     * without error and serves a mixture of two installations.
     */
    public function test_a_non_empty_destination_is_refused(): void
    {
        $this->backup($this->temporary.'/out');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('never merged into another');

        app(Backup::class)->write($this->temporary.'/out');
    }

    /** A skipped table is recorded, so an omission can never be invisible. */
    public function test_a_skipped_table_is_recorded_in_the_manifest(): void
    {
        /*
         * A row in the skipped table, so leaving it out is visible: the table
         * was empty, so a dump that recorded the skip and dumped it anyway
         * passed (RM-770, B59-8). The dump reads through this connection, so
         * it sees the transaction's row; the control backup shows it.
         */
        DB::table('access_decisions')->insert([
            'id' => Uuid::v7(),
            'decided_on' => now()->toDateString(),
            'decided_at' => now()->format('Y-m-d H:i:s.v'),
            'outcome' => 'deny',
            'surface' => 'proxy',
            'status' => 403,
            'reason_code' => 'backup_skip_marker',
            'required_level' => 'members',
            'established_level' => 'public',
        ]);

        $manifest = $this->backup($this->temporary.'/out', ['access_decisions']);

        /** @var array<string, array<string, mixed>> $items */
        $items = $manifest['items'];

        $this->assertSame(['access_decisions'], $items[BackupItem::Database->value]['skipped_tables']);

        $dump = (string) file_get_contents($this->temporary.'/out/database.sql');
        $this->assertStringNotContainsString('INSERT INTO `access_decisions`', $dump);
        $this->assertStringNotContainsString('backup_skip_marker', $dump);
        $this->assertStringContainsString('INSERT INTO `migrations`', $dump, 'the rest of the database was dumped');

        $this->backup($this->temporary.'/control');
        $this->assertStringContainsString('backup_skip_marker', (string) file_get_contents($this->temporary.'/control/database.sql'), 'the control: unskipped, the row is in the dump');
    }

    /** `--checksums` is what the drill uses to claim byte-identity. */
    public function test_checksums_record_a_digest_per_file(): void
    {
        app(Backup::class)->write($this->temporary.'/out', true);

        $lines = (string) file_get_contents($this->temporary.'/out/'.Backup::CHECKSUMS);

        $this->assertStringContainsString('artifacts/project/en/latest/index.html', $lines);
        $this->assertStringContainsString(
            (string) hash_file('sha256', $this->temporary.'/artifacts-live/project/en/latest/index.html'),
            $lines,
        );
    }

    /** A clean archive passes every pre-flight check. */
    public function test_a_fresh_backup_passes_its_own_preflight(): void
    {
        $this->backup($this->temporary.'/out');

        $findings = app(Restore::class)->preflight($this->temporary.'/out');

        $this->assertFalse(Restore::blocked($findings), (string) json_encode($findings));

        $byCheck = array_column($findings, 'status', 'check');

        $this->assertSame('ok', $byCheck['Manifest']);
        $this->assertSame('ok', $byCheck['APP_KEY']);
        $this->assertSame('ok', $byCheck['Artifacts']);
    }

    /**
     * 🛑 D2-03: a restore drops and recreates every table, so the
     * hardened application account is refused in the pre-flight, before the
     * first `DROP`, and told to restore as the database's owner.
     */
    public function test_the_hardened_application_account_is_refused_before_anything_is_dropped(): void
    {
        $this->backup($this->temporary.'/out');

        $this->assertSame('ok', $this->finding(app(Restore::class)->preflight($this->temporary.'/out'), 'Database account')['status']);

        $this->hardenedPrincipal();
        DB::setDefaultConnection($this->hardenedConnection);

        try {
            $findings = app(Restore::class)->preflight($this->temporary.'/out');
        } finally {
            DB::setDefaultConnection('mysql');
        }

        $account = $this->finding($findings, 'Database account');

        $this->assertTrue(Restore::blocked($findings));
        $this->assertSame('fail', $account['status']);
        $this->assertStringContainsString('lacks ALTER, CREATE, DROP, INDEX, REFERENCES', $account['detail']);
        $this->assertStringContainsString('owner', $account['detail']);
    }

    /**
     * 🛑 The headline refusal of this whole round.
     *
     * A wrong `APP_KEY` restores every row perfectly and strands every provider
     * secret (§9.1.7). The failure is invisible for as long as nobody runs a
     * build, and by then the right key may be gone. The key check value turns
     * that into a refusal before anything is written.
     */
    public function test_a_different_app_key_blocks_the_restore(): void
    {
        $this->backup($this->temporary.'/out');

        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        $findings = app(Restore::class)->preflight($this->temporary.'/out');

        $this->assertTrue(Restore::blocked($findings));

        $key = $this->finding($findings, 'APP_KEY');

        $this->assertSame('fail', $key['status']);
        $this->assertStringContainsString('unrecoverable', $key['detail']);
    }

    /** An absent key is a different incident from a wrong one, and says so. */
    public function test_a_missing_audit_key_is_a_failure_naming_what_it_costs(): void
    {
        $this->backup($this->temporary.'/out');

        config()->set('docup.audit.key', null);

        $findings = app(Restore::class)->preflight($this->temporary.'/out');
        $audit = $this->finding($findings, 'DOCUP_AUDIT_KEY');

        $this->assertSame('fail', $audit['status']);
        $this->assertStringContainsString('is not configured here', $audit['detail']);
        $this->assertStringContainsString('no longer provable', $audit['detail']);
    }

    /** A key the backup never had is a warning: nothing was sealed under it. */
    public function test_a_key_the_backup_never_had_is_only_a_warning(): void
    {
        config()->set('docup.audit.key', null);

        $this->backup($this->temporary.'/out');

        config()->set('docup.audit.key', str_repeat('k', 32));

        $findings = app(Restore::class)->preflight($this->temporary.'/out');

        $this->assertFalse(Restore::blocked($findings));
        $this->assertSame('warn', $this->finding($findings, 'DOCUP_AUDIT_KEY')['status']);
    }

    /** 🛑 A truncated dump is caught by its digest, before it is applied. */
    public function test_a_truncated_dump_blocks_the_restore(): void
    {
        $this->backup($this->temporary.'/out');

        $dump = $this->temporary.'/out/database.sql';
        file_put_contents($dump, substr((string) file_get_contents($dump), 0, 200));

        $findings = app(Restore::class)->preflight($this->temporary.'/out');

        $this->assertTrue(Restore::blocked($findings));
        $this->assertStringContainsString(
            'truncated or altered',
            $this->finding($findings, 'Database dump')['detail'],
        );
    }

    /** 🛑 A file missing from the tree is caught by the tree digest. */
    public function test_a_missing_artifact_blocks_the_restore(): void
    {
        $this->backup($this->temporary.'/out');

        unlink($this->temporary.'/out/artifacts/project/en/latest/index.html');

        $findings = app(Restore::class)->preflight($this->temporary.'/out');

        $this->assertTrue(Restore::blocked($findings));
        $this->assertStringContainsString(
            'missing, extra or truncated',
            $this->finding($findings, 'Artifacts')['detail'],
        );
    }

    /** A directory with no manifest holds an interrupted backup. */
    public function test_a_directory_without_a_manifest_is_refused(): void
    {
        mkdir($this->temporary.'/half', 0o755, true);
        file_put_contents($this->temporary.'/half/database.sql', '-- partial');

        $findings = app(Restore::class)->preflight($this->temporary.'/half');

        $this->assertTrue(Restore::blocked($findings));
        $this->assertStringContainsString('written last', $findings[0]['detail']);
    }

    /** The command refuses to write without `--confirm`, like `docup:erase`. */
    public function test_the_command_runs_preflight_only_without_confirm(): void
    {
        $this->backup($this->temporary.'/out');

        $exit = Artisan::call('docup:restore', ['--source' => $this->temporary.'/out']);
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Re-run with', $output);
        $this->assertStringContainsString('--confirm', $output);
    }

    /** The fingerprint is a key check value, not the key. */
    public function test_a_fingerprint_reveals_nothing_of_the_key(): void
    {
        $key = 'base64:'.base64_encode(random_bytes(32));

        config()->set('app.key', $key);

        $fingerprint = (string) KeyFingerprint::current()['APP_KEY'];

        $this->assertSame(16, strlen($fingerprint));
        $this->assertStringNotContainsString($fingerprint, $key);
        $this->assertSame($fingerprint, KeyFingerprint::of($key), 'the same key must fingerprint the same way');
        $this->assertNotSame($fingerprint, KeyFingerprint::of($key.'x'));
    }

    /**
     * @param  list<string>  $skip
     * @return array<string, mixed>
     */
    private function backup(string $destination, array $skip = []): array
    {
        return app(Backup::class)->write($destination, false, $skip);
    }

    /**
     * @param  list<array{status: string, check: string, detail: string}>  $findings
     * @return array{status: string, check: string, detail: string}
     */
    private function finding(array $findings, string $check): array
    {
        foreach ($findings as $finding) {
            if ($finding['check'] === $check) {
                return $finding;
            }
        }

        $this->fail('no pre-flight finding named '.$check);
    }

    private function removeTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($path);
    }
}
