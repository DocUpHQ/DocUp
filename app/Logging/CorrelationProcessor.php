<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Puts §15.1's request identifier on every log record.
 *
 * The identifier itself lives in {@see RequestId}; this is only the half that
 * reaches Monolog. It goes in `extra` rather than `context` because `context`
 * belongs to the caller — a `Log::info($msg, ['request_id' => …])` somewhere
 * would be silently overwritten, and an operator debugging that would have no
 * way to tell which layer won.
 */
final class CorrelationProcessor implements ProcessorInterface
{
    /**
     * 🛑 Resolved per record, not held.
     *
     * A processor is constructed once, when the channel is first used, and a
     * queue worker's channel outlives thousands of jobs. {@see RequestId} is
     * registered **scoped** precisely so each job gets its own, so holding the
     * instance here would pin the first job's identifier onto every later
     * one — correlation that is confidently wrong, which is worse than none.
     */
    public function __invoke(LogRecord $record): LogRecord
    {
        $id = $this->requestId();

        if (! $id instanceof RequestId) {
            return $record;
        }

        $extra = $record->extra;
        $extra['request_id'] = $id->value();

        $upstream = $id->upstream();

        // Only when there was one. An always-present `null` would make every
        // log line a byte longer and teach an operator's eye to skip the field.
        if ($upstream !== null) {
            $extra['upstream_request_id'] = $upstream;
        }

        return $record->with(extra: $extra);
    }

    /**
     * Fails open: a log line is never worth an exception.
     *
     * Monolog is used outside a booted application in at least one place the
     * framework controls — the emergency logger, built when the container
     * itself could not be configured. A record with no identifier is a small
     * loss; a throw from inside the logger that reports the first failure is a
     * complete one.
     */
    private function requestId(): ?RequestId
    {
        try {
            return app(RequestId::class);
        } catch (\Throwable) {
            return null;
        }
    }
}
