<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Install;

use Illuminate\Process\Factory;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 🛑 What the installer does from an image, which holds no `.env` (RM-29).
 *
 * In a checkout it writes a missing key to the file beside the code. An image
 * has no such file and cannot make one, so a key made there would be lost with
 * the container, and everything encrypted with it. It has to refuse, and to
 * say what makes the key where it will be kept.
 */
final class InstallKeysTest extends TestCase
{
    private string $checkout;

    private string $image;

    protected function setUp(): void
    {
        parent::setUp();

        $this->checkout = $this->app->basePath();
        $this->image = sys_get_temp_dir().'/docup-image-'.bin2hex(random_bytes(6));

        // Something called `.env` that no key can be written to. The suite
        // runs as root, for whom a read-only file is still a writable one.
        mkdir($this->image.'/.env', recursive: true);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->checkout);
        rmdir($this->image.'/.env');
        rmdir($this->image);

        parent::tearDown();
    }

    /** @return array<string, array{string, string, string}> */
    public static function keys(): array
    {
        return [
            'the application key' => ['app.key', 'APP_KEY', 'openssl rand -base64 32'],
            'the audit key' => ['docup.audit.key', 'DOCUP_AUDIT_KEY', 'openssl rand -hex 32'],
        ];
    }

    #[DataProvider('keys')]
    public function test_a_missing_key_stops_the_install_with_the_command_that_makes_it(string $setting, string $name, string $command): void
    {
        config()->set($setting, '');
        $this->app->setBasePath($this->image);

        $exit = Artisan::call('docup:install', ['--no-interaction' => true, '--skip-migrations' => true]);
        $said = Artisan::output();

        $this->assertSame(1, $exit, $said);
        $this->assertStringContainsString($name.' is not set', $said);
        $this->assertStringContainsString($command, $said);
        $this->assertStringContainsString('docker compose up -d', $said);

        // It stopped there: nothing later ran without the key.
        $this->assertStringNotContainsString('origin separation', $said);
    }

    /**
     * A password piped in is read from the stream the process was given.
     *
     * Opening `/dev/stdin` by its path opens the pipe again, which an ordinary
     * user may not do to one root made, and that is what
     * `docker compose exec -T` hands the image's user. The password is too
     * short, so being told that is the proof it was read, and no account is
     * made in the suite's database.
     */
    public function test_a_piped_password_is_read(): void
    {
        $result = (new Factory)
            ->path($this->checkout)
            ->env(['DB_DATABASE' => (string) config('database.connections.mysql.database')])
            ->input('short')
            ->run(['php', 'artisan', 'docup:install', '--no-interaction', '--skip-migrations',
                '--admin-name=Grace Hopper', '--admin-email=grace@example.test', '--admin-password-file=/dev/stdin']);

        $said = $result->output().$result->errorOutput();

        $this->assertStringNotContainsString('needs a readable', $said);
        $this->assertStringContainsString('no account created', $said);
    }
}
