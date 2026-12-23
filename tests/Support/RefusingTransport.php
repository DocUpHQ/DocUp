<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Egress\EgressOptions;
use App\Egress\EgressResponse;
use App\Egress\Transport;
use App\Previews\PreviewAnnouncer;
use Tests\TestCase;

/**
 * The transport the suite gets when a test has not faked one.
 *
 * 🛑 **Bound by default in {@see TestCase}, and the reason is Phase
 * 32.** Until §8.20.5 nothing in a request path made an outbound provider
 * API call — every provider interaction was an inbound webhook or git
 * through the §8.5.7 credential helper — so an unfaked transport was
 * harmless. {@see PreviewAnnouncer} changed that: a delivery
 * now posts a status check, and a fixture that happens to attach a
 * credential would have the test suite calling `api.github.com` for real,
 * with a token, from CI.
 *
 * The failure that guards against is loud on purpose. §8.20.5 requires the
 * announcer to swallow every error, so a real network call that failed would
 * be *silently* swallowed and the test would pass — the suite would be
 * making unannounced outbound calls and nothing would say so.
 *
 * 🛑 The exception alone did not surface it: the announcer's own
 * `catch (\Throwable)` swallowed it, so the caller this class names was the
 * one it could not report (RM-773, B72-2). Every attempt is therefore also
 * recorded, and {@see TestCase::tearDown()} fails the test when the list is
 * not empty, whoever caught the exception.
 *
 * A test that means to exercise egress replaces this with
 * {@see FakeTransport}, which is a one-line `$this->app->instance()`.
 */
final class RefusingTransport implements Transport
{
    /** @var list<string> every request refused, as `METHOD url` */
    public array $attempted = [];

    /** @param  array<string, string>  $headers */
    public function send(
        string $method,
        string $url,
        string $host,
        int $port,
        string $pinnedAddress,
        array $headers,
        EgressOptions $options,
        ?string $body = null,
    ): EgressResponse {
        $this->attempted[] = $method.' '.$url;

        throw new \RuntimeException(
            "The test suite attempted a real outbound request: {$method} {$url}. "
            .'Bind Tests\Support\FakeTransport for Transport::class in this test.',
        );
    }
}
