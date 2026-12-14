<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Retention;

use App\Providers\AppServiceProvider;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use Illuminate\Log\Logger as LaravelLogger;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 §20.3's application-log period is the one the log rotation keeps (RM-59).
 *
 * The registry carried a figure (`DOCUP_LOG_RETENTION_DAYS`, 90, clamped
 * 7..400) and named an owner, `log-rotation`, that did not exist. The shipped
 * channel was `single`, one file never rotated; the `daily` channel read
 * `LOG_DAILY_DAYS` (14); and `docup:retention:report` printed 90 days for logs
 * that were kept for ever. Each test here fails on that arrangement.
 */
final class ApplicationLogRetentionTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string|null, 1: int}>
     */
    public static function figures(): iterable
    {
        yield 'unset: the registry default' => [null, 90];
        yield 'set within bounds' => ['30', 30];
        yield 'below the floor: clamped up' => ['3', 7];
        yield 'above the ceiling: clamped down' => ['1000', 400];
    }

    #[Test]
    #[DataProvider('figures')]
    public function the_daily_channel_keeps_the_registry_figure(?string $configured, int $kept): void
    {
        config()->set('retention.classes.application_logs.days', $configured);
        (new AppServiceProvider($this->app))->register();

        $this->assertSame($kept, app(Retention::class)->days(RetentionClass::ApplicationLogs));
        $this->assertSame($kept, config('logging.channels.daily.max_files'));
        $this->assertSame($kept, $this->maxFilesOfTheBuiltChannel());
    }

    #[Test]
    public function the_shipped_configuration_rotates_rather_than_growing_one_file(): void
    {
        $example = (string) file_get_contents(base_path('.env.example'));

        $this->assertMatchesRegularExpression('/^LOG_STACK=daily,stderr$/m', $example, 'the shipped stack must include the rotated channel');
        $this->assertDoesNotMatchRegularExpression('/^LOG_LEVEL=debug$/m', $example, 'debug is a development level, not a shipped default');
        $this->assertSame('daily', config('logging.channels.daily.driver'));
    }

    #[Test]
    public function the_registry_names_the_channel_that_sweeps_it(): void
    {
        $owner = app(Retention::class)->owner(RetentionClass::ApplicationLogs);

        $this->assertSame('logging.channels.daily', $owner);
        // The owner is a configuration path, and the path must lead to a real rotating channel.
        $this->assertSame('daily', config((string) $owner.'.driver'));
    }

    /**
     * The handler Laravel builds from the configuration, so the test proves
     * the number reaches Monolog rather than stopping in the config array.
     */
    private function maxFilesOfTheBuiltChannel(): int
    {
        Log::forgetChannel('daily');

        $channel = Log::channel('daily');
        $this->assertInstanceOf(LaravelLogger::class, $channel);

        $logger = $channel->getLogger();
        $this->assertInstanceOf(Logger::class, $logger);

        foreach ($logger->getHandlers() as $handler) {
            if ($handler instanceof RotatingFileHandler) {
                $maxFiles = (new \ReflectionProperty(RotatingFileHandler::class, 'maxFiles'))->getValue($handler);
                $this->assertIsInt($maxFiles);

                return $maxFiles;
            }
        }

        $this->fail('the daily channel built no RotatingFileHandler');
    }
}
