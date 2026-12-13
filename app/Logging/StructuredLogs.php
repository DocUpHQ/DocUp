<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\SlackWebhookHandler;
use Monolog\Logger as MonologLogger;

/**
 * The log tap that makes a channel structured (§15.1).
 *
 * Two things, because they are the two halves of one sentence in §15.1
 * ("structured JSON logs with a request identifier"): one JSON object per
 * line, and {@see CorrelationProcessor} on every record.
 *
 * 🛑 Declared on every channel in `config/logging.php` **after**
 * {@see RedactSecrets}, and the ordering is load-bearing in a way that reads
 * backwards. Monolog runs processors LIFO — last pushed, first run — so the
 * tap listed second pushes second and runs FIRST. Listing this one second is
 * therefore what keeps the redactor LAST, seeing the `extra` fields this
 * processor added rather than running before they exist. Swapping the two
 * lines in the config would leave an unredacted field in every record, and
 * nothing would look wrong.
 */
final class StructuredLogs
{
    /**
     * Add §15.1's correlation processor to the channel.
     *
     * @throws \LogicException when the channel is not Monolog, and so cannot carry one
     */
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        /*
         * Same guard, and the same reasoning, as the redaction tap: a channel
         * whose driver returns a non-Monolog logger silently cannot carry a
         * processor, and a correlation identifier that is absent only on the
         * one channel somebody added last month is worse than one that is
         * absent everywhere, because nobody goes looking for it.
         */
        if (! $monolog instanceof MonologLogger) {
            throw new \LogicException(
                'the SPEC 15.1 correlation tap needs a Monolog channel; '.$monolog::class.' cannot carry a processor',
            );
        }

        $monolog->pushProcessor(new CorrelationProcessor);

        if (! self::wantsJson()) {
            return;
        }

        foreach ($monolog->getHandlers() as $handler) {
            if (! $handler instanceof FormattableHandlerInterface) {
                continue;
            }

            /*
             * 🛑 Slack is the exception, not an oversight. Its handler's
             * formatter builds the webhook's own attachment payload; replacing
             * it does not produce JSON logs in Slack, it produces a channel
             * that silently stops delivering. §15.1 is about the log stream an
             * operator aggregates, and Slack is an alerting sink, not that.
             */
            if ($handler instanceof SlackWebhookHandler) {
                continue;
            }

            $handler->setFormatter(self::formatter());
        }
    }

    /**
     * One JSON object per line, traces included.
     *
     * `includeStacktraces` matters: Laravel's default `LineFormatter` prints
     * the trace, so without this the move to structured logs would have made
     * every exception LESS debuggable than the text log it replaced — a
     * regression nobody would notice until the first incident.
     */
    private static function formatter(): JsonFormatter
    {
        return new JsonFormatter(
            batchMode: JsonFormatter::BATCH_MODE_NEWLINES,
            appendNewline: true,
            ignoreEmptyContextAndExtra: true,
            includeStacktraces: true,
        );
    }

    /**
     * Whether this installation wants JSON (§15.1), and why `text` exists.
     *
     * JSON is the default because §15.1 requires structured logs and an
     * operator who has to opt in to a requirement will not. `text` is offered
     * for exactly one case the exit criteria care about: the first fifteen
     * minutes, when somebody is reading `laravel.log` with `tail` by hand and
     * a wall of JSON is a worse first impression than a wall of text.
     */
    public static function wantsJson(): bool
    {
        $format = config('docup.logging.format', 'json');

        // A non-string value is a misconfigured key, and the safe reading of a
        // misconfigured key is the one the requirement asks for.
        return ! is_string($format) || strtolower(trim($format)) !== 'text';
    }
}
