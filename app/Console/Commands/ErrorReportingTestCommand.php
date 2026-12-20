<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Egress\SentryTransport;
use App\Logging\SentryEvents;
use Illuminate\Console\Command;
use Sentry\State\HubInterface;

/**
 * Send one test event to the configured Sentry project (SPEC 15.1, RM-375).
 *
 * 🛑 Through the same hub, cleaner and transport a real error takes, so a
 * test that arrives proves the path a real error uses. The SDK's own
 * `sentry:test` builds a client of its own and bypasses both
 * {@see SentryEvents} and {@see SentryTransport}; the operator guide names
 * this command instead.
 *
 * The SDK reports an event id whether or not the send succeeded, so this
 * checks first that something answers at the DSN's host and says plainly
 * that the event is confirmed only when it shows in Sentry.
 */
final class ErrorReportingTestCommand extends Command
{
    /** The message the test event carries, so it is easy to find in Sentry. */
    public const string MESSAGE = 'DocUp error reporting test, sent by docup:error-reporting:test';

    protected $signature = 'docup:error-reporting:test
        {--json : Machine-readable output}';

    protected $description = 'Send a test event to the Sentry project in DOCUP_SENTRY_DSN';

    /**
     * Send it, or say why not.
     *
     * @param  HubInterface  $hub  the hub real errors are reported through
     */
    public function handle(HubInterface $hub): int
    {
        $dsn = config('sentry.dsn');
        $origin = is_string($dsn) ? SentryTransport::originOf($dsn) : null;

        $refusal = match (true) {
            ! is_string($dsn) || trim($dsn) === '' => 'DOCUP_SENTRY_DSN is not set, so error reporting is off.',
            $origin === null => 'DOCUP_SENTRY_DSN is not a Sentry DSN DocUp can send to.',
            ! SentryTransport::answers($dsn) => 'Nothing answers at '.$origin.'.',
            default => null,
        };

        if ($refusal !== null) {
            return $this->report(false, $origin, null, $refusal);
        }

        $id = $hub->captureMessage(self::MESSAGE);
        $hub->getClient()?->flush();

        return $this->report(
            $id !== null,
            $origin,
            $id === null ? null : (string) $id,
            $id === null
                ? 'The event was dropped before it was sent.'
                : 'Sent. Look for "'.self::MESSAGE.'" in the project\'s Issues within a minute.',
        );
    }

    /** Print the outcome, and return the exit code it deserves. */
    private function report(bool $sent, ?string $destination, ?string $id, string $detail): int
    {
        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'sent' => $sent,
                'destination' => $destination,
                'event_id' => $id,
                'detail' => $detail,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->newLine();
            $this->line($sent ? '  <fg=green>sent</>  to '.$destination.' (event '.$id.')' : '  <fg=red>not sent</>');
            $this->line('  '.$detail);
            $this->newLine();
        }

        return $sent ? self::SUCCESS : self::FAILURE;
    }
}
