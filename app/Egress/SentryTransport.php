<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Egress;

use App\Logging\SentryEvents;
use Sentry\Client;
use Sentry\Dsn;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Request;
use Sentry\HttpClient\Response;
use Sentry\Options;

/**
 * The wire to Sentry — SPEC 15.1's optional error reporting (RM-375).
 *
 * ## 🛑 Why this is in `App\Egress` and why it is not `HardenedEgressClient`
 *
 * {@see MeilisearchTransport} sets the precedent and its reasoning holds here
 * word for word. It is **in this namespace** because §8.3.9's architecture
 * test forbids any HTTP mechanism anywhere else, and the SDK's own client is
 * replaced by this one so that a reviewer looking for everything that speaks
 * HTTP finds Sentry too. It is **not** `HardenedEgressClient` because that
 * client's address policy is for URLs derived from tenant configuration, and
 * the DSN is the operator's: one key in the installation's environment, in
 * the same class as `DB_HOST`, often a self-hosted Sentry on a private
 * address that policy would refuse.
 *
 * So the controls are the ones that matter for a destination nobody but the
 * operator can name:
 *
 * - the only URL is the DSN's own envelope endpoint, http or https;
 * - no redirect is followed, because a redirect is a destination nobody set;
 * - one short clock for the whole exchange, so a Sentry that has gone away
 *   costs a failing request two seconds rather than the SDK's default five
 *   per event;
 * - the response is capped mid-transfer, and never read beyond its status;
 * - a failure reports curl's error **number**, never its message, which can
 *   carry the host and an address.
 *
 * The body is the SDK's envelope, built from an event that
 * {@see SentryEvents::scrub()} has already cleaned.
 */
final class SentryTransport implements HttpClientInterface
{
    /** Seconds for the whole exchange, connecting included. */
    private const int TIMEOUT_SECONDS = 2;

    /** Seconds to connect, inside the same clock. */
    private const int CONNECT_TIMEOUT_SECONDS = 1;

    /** Sentry answers with a few hundred bytes; anything past this is not Sentry. */
    private const int MAX_RESPONSE_BYTES = 64 * 1024;

    /**
     * @param  string  $sdkIdentifier  sent in Sentry's auth header, as the SDK's own client does
     * @param  string  $sdkVersion  likewise
     */
    public function __construct(
        private readonly string $sdkIdentifier,
        private readonly string $sdkVersion,
    ) {}

    /**
     * Send one envelope to the DSN's endpoint.
     *
     * @param  Request  $request  the SDK's envelope
     * @param  Options  $options  where the DSN is read from
     * @return Response status 0 with curl's error number when nothing answered
     */
    public function sendRequest(Request $request, Options $options): Response
    {
        $dsn = $options->getDsn();
        $body = $request->getStringBody();

        if ($dsn === null || $body === null) {
            return new Response(0, [], 'no destination or no body');
        }

        $endpoint = self::endpointOf($dsn);

        if ($endpoint === null) {
            return new Response(0, [], 'the DSN does not name an http or https endpoint');
        }

        /*
         * The two headers Sentry's own transport sends, built here from public
         * API: Sentry\Util\Http, which builds them there, is internal to the SDK
         * and may change in any release (RM-838).
         */
        $headers = [
            'Content-Type: application/x-sentry-envelope',
            'X-Sentry-Auth: Sentry sentry_version='.Client::PROTOCOL_VERSION
                .', sentry_client='.$this->sdkIdentifier.'/'.$this->sdkVersion
                .', sentry_key='.$dsn->getPublicKey(),
        ];
        $captured = 0;
        $exceeded = false;

        $handle = curl_init();

        curl_setopt_array($handle, [
            CURLOPT_URL => $endpoint,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => $this->sdkIdentifier.'/'.$this->sdkVersion,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_NOSIGNAL => true,

            /*
             * Counted and discarded: Sentry's reply is an event id the SDK
             * does not need, and a reply that keeps coming is not Sentry.
             */
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $_, string $chunk) use (&$captured, &$exceeded): int {
                $captured += strlen($chunk);

                if ($captured > self::MAX_RESPONSE_BYTES) {
                    $exceeded = true;

                    return 0;
                }

                return strlen($chunk);
            },
        ]);

        curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($handle);

        if ($exceeded) {
            return new Response(0, [], 'the response exceeded the byte cap');
        }

        if ($error !== 0 || $status === 0) {
            return new Response(0, [], 'curl error '.$error);
        }

        return new Response($status, [], $status >= 400 ? 'status '.$status : '');
    }

    /**
     * Whether something answers HTTP at the DSN's host, for `docup:doctor`.
     *
     * Any status counts: the question is whether the host is there, not
     * whether it accepts a request with no envelope in it. Nothing is sent
     * but a `HEAD` of the origin.
     *
     * @param  string  $dsn  the configured DSN
     */
    public static function answers(string $dsn): bool
    {
        $origin = self::originOf($dsn);

        if ($origin === null) {
            return false;
        }

        $handle = curl_init();

        curl_setopt_array($handle, [
            CURLOPT_URL => $origin.'/',
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_NOSIGNAL => true,
        ]);

        curl_exec($handle);

        return curl_errno($handle) === 0 && (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE) > 0;
    }

    /**
     * The DSN's scheme, host and port, or null when it is not a DSN this
     * transport would send to. Public and a function of its argument alone,
     * so `docup:doctor` and the tests ask the same question.
     *
     * @param  string  $dsn  the configured DSN
     * @return non-empty-string|null
     */
    public static function originOf(string $dsn): ?string
    {
        try {
            $parsed = Dsn::createFromString(trim($dsn));
        } catch (\InvalidArgumentException) {
            return null;
        }

        $scheme = strtolower($parsed->getScheme());

        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        $default = $scheme === 'https' ? 443 : 80;

        return $scheme.'://'.$parsed->getHost().($parsed->getPort() === $default ? '' : ':'.$parsed->getPort());
    }

    /**
     * The envelope endpoint, re-derived from the parsed DSN rather than echoed.
     *
     * @return non-empty-string|null
     */
    private static function endpointOf(Dsn $dsn): ?string
    {
        $origin = self::originOf((string) $dsn);

        return $origin === null ? null : $origin.$dsn->getPath().'/api/'.$dsn->getProjectId().'/envelope/';
    }
}
