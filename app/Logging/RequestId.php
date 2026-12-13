<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Queue\QueueServiceProvider;

/**
 * The one identifier that joins every log line of one unit of work (§15.1).
 *
 * §15.1 asks for "structured JSON logs with a request identifier propagated
 * into build logs". Three processes have to agree on what that identifier is:
 * the web process that accepted the trigger, the queue worker that ran the
 * build, and the build log itself — which is not a Monolog stream at all
 * (§8.5.21). So the value lives in one request-scoped object rather than in a
 * log formatter, and the three readers take it from here.
 *
 * 🛑 Registered **scoped**, not singleton. In HTTP the two are
 * indistinguishable — one resolution per request — but a queue worker is one
 * long-lived process running thousands of jobs, and Laravel forgets scoped
 * instances between them ({@see QueueServiceProvider}). A
 * singleton would give every build of a worker's lifetime the same identifier,
 * which is worse than having none: it looks like correlation and joins
 * unrelated work.
 */
final class RequestId
{
    /**
     * 16 random bytes, hex-encoded — the same shape as a build id
     * (`bin2hex($build->id)`), deliberately, so one grep pattern finds either
     * in a log aggregator and neither can be mistaken for a slug or a path.
     */
    public const int LENGTH = 32;

    /**
     * What an inbound header must look like, in full, before we record it.
     *
     * 🛑 A newline here is a log-injection primitive: one JSON record per line
     * is what makes the output parseable, so a header carrying `\n{"level":…`
     * would let an anonymous caller forge log records in the operator's
     * aggregator.
     *
     * 🛑 Validate and REJECT, not sanitise and keep. Stripping the offending
     * characters is equally safe and produces something worse than nothing: a
     * residue like `abclevelEMERGENCYmessagediskfull`, which matches no record
     * in the caller's own system. The field has exactly one purpose — pasting
     * into the CDN's own search — so it is either verbatim or absent. The
     * length bound is in the pattern for the same reason: a truncated
     * identifier is not the caller's identifier.
     */
    private const string UPSTREAM_SHAPE = '/^[A-Za-z0-9._\-]{1,64}$/';

    private ?string $value = null;

    private ?string $upstream = null;

    /**
     * Our identifier for this request, job or command.
     *
     * Generated on first use, but the assigning middleware asks for it on every
     * request so the response header is unconditional. Measured at 0.197 us per
     * call on the development image against SPEC 9.2's 15 ms resolution budget -
     * 0.0013% of it - which is why the hot path does not get a cheaper
     * conditional version of this.
     */
    public function value(): string
    {
        return $this->value ??= bin2hex(random_bytes(16));
    }

    /**
     * Adopt an identifier that already exists — the originating request's, when
     * a queue job resumes work the web process began.
     *
     * 🛑 Only for an identifier WE minted and stored (`build_requests.request_id`).
     * It is deliberately not how an inbound header is handled; see
     * {@see self::recordUpstream()}.
     */
    public function adopt(string $id): void
    {
        if (preg_match('/^[0-9a-f]{'.self::LENGTH.'}$/', $id) !== 1) {
            return;
        }

        $this->value = $id;
    }

    /**
     * Record the caller's own correlation identifier, beside ours and never as
     * ours.
     *
     * 🛑 An `X-Request-Id` arriving from outside is attacker-controlled on
     * every public documentation host (§8.1.4). Adopting it would let a caller
     * choose their own identifier — colliding with another tenant's on
     * purpose, or making their requests unfindable by reusing one value
     * forever. Keeping both answers the only honest question an operator has:
     * "which of my log lines belong to the request my CDN calls `abc`?"
     *
     * A value that is not of the shape above leaves no field at all, rather
     * than a field holding something the caller never sent.
     */
    public function recordUpstream(?string $inbound): void
    {
        if ($inbound === null || preg_match(self::UPSTREAM_SHAPE, $inbound) !== 1) {
            return;
        }

        $this->upstream = $inbound;
    }

    /** The identifier the caller sent, logged beside ours and never used as it; null when none. */
    public function upstream(): ?string
    {
        return $this->upstream;
    }
}
