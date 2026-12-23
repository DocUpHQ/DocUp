<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds\Log;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * §8.5.22's optional WebSocket profile, as the one thing it pushes.
 *
 * > "Build logs MUST be exposed through one offset-addressed contract
 * > … consumable by both transports. Polling MUST be the default and the
 * > only thing in the core compose file; WebSocket streaming MUST be an
 * > optional profile."
 *
 * 🛑 **This event carries a cursor, not a log line, and that is the whole
 * design.** "One contract, both transports" is only true if the WebSocket
 * says *where to read from* rather than *what was written*: a client that
 * receives this fetches the page it was already entitled to, through the
 * same endpoint, under the same authorisation, with the same gap
 * reporting. Pushing the lines themselves would be a second serialisation
 * of one log — and the two would disagree eventually, with the untested
 * one being whichever the suite does not poll.
 *
 * 🛑 It also means the WebSocket grants nothing. A listener still has to
 * be allowed to read the log by `BuildAccess`; the socket only saves it
 * from asking every second.
 *
 * Broadcast on a **private** channel, authorised in `routes/channels.php`
 * by the same policy as the endpoint.
 *
 * 🛑 Sent at once, never queued, and not at all under the default `null`
 * connection. Queued, a steadily printing build added a job a tick to send
 * nothing, about 9,000 rows in half an hour on a default installation; and
 * where WebSockets were on, the one worker was busy with the build itself,
 * so the live updates went out after it ended (RM-791, B13-19).
 */
final class BuildLogAppended implements ShouldBroadcastNow
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param  string  $buildHex  the build's id as hex, which names its channel
     * @param  int  $next  the sequence number a client should read from
     * @param  bool  $complete  whether the log is finished
     */
    public function __construct(
        /** The build, as 32 hex characters. */
        public readonly string $buildHex,

        /** The `from` a listener should ask the log endpoint for. */
        public readonly int $next,

        /** Whether the build has reached a terminal state. */
        public readonly bool $complete,
    ) {}

    /** Whether there is anywhere to send it: never under the `null` connection. */
    public function broadcastWhen(): bool
    {
        return config('broadcasting.default') !== 'null';
    }

    public function broadcastOn(): Channel
    {
        return new PrivateChannel('builds.'.$this->buildHex);
    }

    /** The event's name on the channel. */
    public function broadcastAs(): string
    {
        return 'log.appended';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return ['next' => $this->next, 'complete' => $this->complete];
    }
}
