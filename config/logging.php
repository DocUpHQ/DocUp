<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

use App\Logging\RedactSecrets;
use App\Logging\StructuredLogs;
use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Processor\PsrLogMessageProcessor;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Log Channel
    |--------------------------------------------------------------------------
    |
    | This option defines the default log channel that is utilized to write
    | messages to your logs. The value provided here should match one of
    | the channels present in the list of "channels" configured below.
    |
    */

    'default' => env('LOG_CHANNEL', 'stack'),

    /*
    |--------------------------------------------------------------------------
    | Deprecations Log Channel
    |--------------------------------------------------------------------------
    |
    | This option controls the log channel that should be used to log warnings
    | regarding deprecated PHP and library features. This allows you to get
    | your application ready for upcoming major versions of dependencies.
    |
    */

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => env('LOG_DEPRECATIONS_TRACE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Log Channels
    |--------------------------------------------------------------------------
    |
    | Here you may configure the log channels for your application. Laravel
    | utilizes the Monolog PHP logging library, which includes a variety
    | of powerful log handlers and formatters that you're free to use.
    |
    | Available drivers: "single", "daily", "monthly", "slack", "syslog",
    |                    "errorlog", "monolog", "custom", "stack"
    |
    */

    'channels' => [

        /*
    |--------------------------------------------------------------------------
    | 🛑 Every channel redacts secrets (SPEC 8.5.21)
    |--------------------------------------------------------------------------
    | Phase 05's exit criterion is "no token appears in any log, at any log
    | level". The level is the easy half - Monolog applies a processor to every
    | record a channel accepts, whatever its level. The hard half is the
    | CHANNEL: the criterion is lost not by somebody forgetting a level but by
    | a channel being added for a new deployment profile six phases from now,
    | by somebody who has never read this file.
    |
    | So `ArchitectureTest::test_every_log_channel_redacts_secrets` fails CI
    | for any channel declared below without the tap. `stack` is exempt because
    | it delegates to the channels it names, `null` because it discards, and
    | `emergency` because Laravel builds it without consulting taps - it is
    | declared there anyway so the intent survives a framework change.
    |
    | 🛑 ORDER. `StructuredLogs` (SPEC 15.1) is listed SECOND on every channel,
    | and that is not cosmetic. Monolog runs processors LIFO - last pushed, first
    | run - so the tap listed second runs FIRST, which leaves RedactSecrets
    | LAST, seeing the `extra` fields the correlation processor added. Swap the
    | two names and the redactor runs against a record that does not yet carry
    | them: an unredacted field in every log line, and nothing looking wrong.
    | `ArchitectureTest` asserts the order, not just the presence.
    */

        'stack' => [
            'driver' => 'stack',
            // .env.example's value, so a .env written without the line gets the same two copies (RM-59).
            'channels' => explode(',', (string) env('LOG_STACK', 'daily,stderr')),
            'ignore_exceptions' => false,
        ],

        'single' => [
            'tap' => [RedactSecrets::class, StructuredLogs::class],
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
        ],

        'daily' => [
            'tap' => [RedactSecrets::class, StructuredLogs::class],
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            /*
             * 🛑 Not read from here. AppServiceProvider::register() replaces
             * it with §20.3's application-log period from the retention
             * registry (DOCUP_LOG_RETENTION_DAYS, clamped to 7..400), so the
             * figure `docup:retention:report` prints is the one the rotation
             * keeps (RM-59). 90 is the registry's default, written here only
             * so a read before that line runs is not Laravel's 7.
             */
            'max_files' => 90,
            'replace_placeholders' => true,
        ],

        'monthly' => [
            'tap' => [RedactSecrets::class, StructuredLogs::class],
            'driver' => 'monthly',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'max_files' => 3,
            'replace_placeholders' => true,
        ],

        'slack' => [
            'tap' => [RedactSecrets::class, StructuredLogs::class],
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL'),
            'username' => env('LOG_SLACK_USERNAME', env('APP_NAME', 'Laravel')),
            'emoji' => env('LOG_SLACK_EMOJI', ':boom:'),
            'level' => env('LOG_LEVEL', 'critical'),
            'replace_placeholders' => true,
        ],

        'papertrail' => [
            'tap' => [RedactSecrets::class, StructuredLogs::class],
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => env('LOG_PAPERTRAIL_HANDLER', SyslogUdpHandler::class),
            'handler_with' => [
                'host' => env('PAPERTRAIL_URL'),
                'port' => env('PAPERTRAIL_PORT'),
                'connectionString' => 'tls://'.env('PAPERTRAIL_URL').':'.env('PAPERTRAIL_PORT'),
            ],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'stderr' => [
            'tap' => [RedactSecrets::class, StructuredLogs::class],
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stderr',
            ],
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'processors' => [PsrLogMessageProcessor::class],
        ],

        /*
         * 🛑 The `log` mailer's own channel, at `debug` whatever LOG_LEVEL is
         * (RM-689, §8.18.3). The mailer writes each message at `debug`, and
         * with the shipped LOG_LEVEL=info every other channel dropped it, so
         * on an installation with no SMTP a password-reset or confirmation
         * mail vanished, where the guide said it would be in the log. The log
         * then holds live links: configuration.md says so.
         */
        'mail' => [
            'tap' => [RedactSecrets::class, StructuredLogs::class],
            'driver' => 'monolog',
            'level' => 'debug',
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stderr',
            ],
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'syslog' => [
            'tap' => [RedactSecrets::class, StructuredLogs::class],
            'driver' => 'syslog',
            'level' => env('LOG_LEVEL', 'debug'),
            'facility' => env('LOG_SYSLOG_FACILITY', LOG_USER),
            'replace_placeholders' => true,
        ],

        'errorlog' => [
            'tap' => [RedactSecrets::class, StructuredLogs::class],
            'driver' => 'errorlog',
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],

        'emergency' => [
            'tap' => [RedactSecrets::class, StructuredLogs::class],
            'path' => storage_path('logs/laravel.log'),
        ],

    ],

];
