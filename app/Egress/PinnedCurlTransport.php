<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Egress;

/**
 * cURL, configured so that none of its defaults can undo §8.3.9.
 *
 * 🛑 **Why raw cURL and not Guzzle or the `Http` facade.** Guzzle's
 * `allow_redirects` default is **on**. The single most important behaviour in
 * this file — that a 3xx is a refusal and never a second request — would then
 * be one forgotten option away from being untrue, in a dependency whose
 * defaults change between majors. §8.3.9 asks for one class that is the sole
 * call site; making that class own the handle outright means the unsafe
 * defaults are never in play, rather than being overridden somewhere a later
 * refactor can drop them.
 *
 * Every option below either implements a clause of §8.3.9 or closes a way of
 * getting round one, and each says which.
 */
final class PinnedCurlTransport implements Transport
{
    /**
     * Cap on response headers, independent of the body cap.
     *
     * A server that never sends a body can still send headers forever, and
     * `CURLOPT_WRITEFUNCTION` never fires for them. 8 KiB is generous for an
     * API response and small enough that the attack is not worth mounting.
     */
    private const MAX_HEADER_BYTES = 8192;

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
        // The client never sends either empty; said here so libcurl is never given one.
        if ($url === '' || $method === '') {
            throw new EgressRefused(EgressRejection::MalformedUrl, $host);
        }

        $handle = curl_init();

        if ($handle === false) {
            throw new EgressRefused(EgressRejection::TransportFailure, $host);
        }

        $responseBody = '';
        $headerBytes = 0;
        $rawHeaders = [];
        $exceededBody = false;
        $exceededHeaders = false;

        $set = curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_NOBODY => $method === 'HEAD',

            /*
             * 🛑 §8.3.9 resolve-then-pin. The URL keeps the hostname — so
             * `Host`, SNI and certificate verification all use the real name —
             * while the connection goes to the address AddressGuard already
             * classified. Passing the IP in the URL instead would break
             * certificate validation and virtual hosting; passing the hostname
             * with no pin would let the resolver answer a second time, which
             * is the window the guard exists to close.
             */
            CURLOPT_RESOLVE => [$host.':'.$port.':'.$pinnedAddress],

            /*
             * 🛑 RM-177 (S2-16): never through a proxy. curl reads `https_proxy`
             * and `ALL_PROXY` from the worker's environment, and a proxy
             * resolves the name itself, so the address pinned above would
             * decide nothing. curl documents an explicitly empty proxy as
             * disabling every proxy, the environment's included.
             */
            CURLOPT_PROXY => '',

            /*
             * 🛑 §8.3.9 "disabled redirects". Belt and braces: the client
             * refuses a 3xx on its own, and cURL is told it may not follow one
             * even if that check were ever removed. The empty redirect
             * protocol set makes a followed redirect impossible rather than
             * merely unconfigured.
             */
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,

            // §8.3.9's 5-second budget, as a wall-clock ceiling on the whole
            // transfer. A per-read timeout would let a slow-drip server hold
            // a worker open indefinitely while never technically stalling.
            CURLOPT_TIMEOUT => $options->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => $options->timeoutSeconds,
            CURLOPT_NOSIGNAL => true,

            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,

            /*
             * A reused connection was pinned by whichever request opened it.
             * Reuse would mean a later request to the same host travelling to
             * an address this request never validated.
             */
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,

            // Never: these are the two options that would put a credential on
            // the wire or in a log without the vault being involved.
            CURLOPT_HTTPAUTH => CURLAUTH_NONE,
            CURLOPT_UNRESTRICTED_AUTH => false,
            CURLOPT_VERBOSE => false,

            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $this->formatHeaders($headers),

            /*
             * 🛑 §8.3.9's 256 KiB cap, enforced **mid-transfer**. Checking the
             * length after the fact is not a cap: by then the bytes are in the
             * worker's memory, which is the resource the cap protects.
             * `CURLOPT_MAXFILESIZE` is not a substitute either — it trusts
             * `Content-Length`, and a hostile server simply omits it.
             */
            CURLOPT_WRITEFUNCTION => function (\CurlHandle $_, string $chunk) use (&$responseBody, &$exceededBody, $options): int {
                if (strlen($responseBody) + strlen($chunk) > $options->maxResponseBytes) {
                    $exceededBody = true;

                    return 0;   // anything short of the chunk length aborts the transfer
                }

                $responseBody .= $chunk;

                return strlen($chunk);
            },

            CURLOPT_HEADERFUNCTION => function (\CurlHandle $_, string $line) use (&$rawHeaders, &$headerBytes, &$exceededHeaders): int {
                $headerBytes += strlen($line);

                if ($headerBytes > self::MAX_HEADER_BYTES) {
                    $exceededHeaders = true;

                    return 0;
                }

                $rawHeaders[] = $line;

                return strlen($line);
            },
        ]);

        /*
         * 🛑 §8.3.9 scheme allowlist, enforced by libcurl as well as by us, so
         * a scheme smuggled past the parser still cannot be spoken. A separate
         * call for the reason the body's is (below): spread into the array
         * above, the two options were renumbered into CURLOPT_TLSAUTH_USERNAME
         * and _PASSWORD, so libcurl restricted nothing and a TLS-SRP build
         * offered SRP ciphers only (RM-580).
         *
         * 🛑 And both calls are checked. curl_setopt_array() stops at the first
         * option it refuses and says so only in its answer; ignored, every
         * option after it, the timeout and the byte cap included, was unset.
         */
        if (! $set || ! curl_setopt_array($handle, $this->protocolOptions($options))) {
            throw new EgressRefused(EgressRejection::TransportFailure, $host, ['pinned' => $pinnedAddress, 'setopt' => false]);
        }

        if ($body !== null) {
            /*
             * 🛑 A separate call, NOT an entry spread into the array above,
             * and the difference is a real defect that was caught by the
             * first real ACME exchange.
             *
             * `...` unpacking **renumbers integer keys**. Every `CURLOPT_*`
             * constant is an integer, so spreading `[CURLOPT_POSTFIELDS =>
             * $body]` into an array literal does not set option 10015 — it
             * appends the value under the next free sequential index, which
             * cURL reads as some unrelated option. The symptom was
             * `curl_setopt_array(): supplied argument is not a valid
             * File-Handle resource`, which names nothing in this file.
             *
             * 🛑 And `CURLOPT_POSTFIELDS` takes a **string**. An array would
             * make cURL choose `multipart/form-data` and invent a boundary;
             * an ACME server answers that with `malformed`, and the caller
             * has already set `Content-Type: application/jose+json` over
             * bytes that are signed exactly as they are.
             *
             * An empty-string body is still a body: RFC 8555 §6.3's
             * POST-as-GET sends `""` and a server distinguishes it from a
             * POST with a payload, so the test is `!== null`.
             */
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $ok = curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        /*
         * No `curl_close()`: deprecated in PHP 8.5 and a no-op since 8.0,
         * where the handle became an object freed by refcount. Calling it
         * emits a deprecation on every outbound request, which is noise in
         * exactly the logs this phase spent effort keeping readable.
         */
        unset($handle);

        if ($exceededBody || $exceededHeaders) {
            throw new EgressRefused(EgressRejection::ResponseTooLarge, $host, ['pinned' => $pinnedAddress]);
        }

        if ($errno === CURLE_OPERATION_TIMEOUTED) {
            throw new EgressRefused(EgressRejection::Timeout, $host, ['pinned' => $pinnedAddress]);
        }

        if ($ok === false || $errno !== CURLE_OK || $status === 0) {
            /*
             * The cURL error number travels; the error *string* does not. It
             * embeds the effective URL, and §8.3.3 does not want a URL in a log
             * line we cannot see the contents of in advance.
             */
            throw new EgressRefused(EgressRejection::TransportFailure, $host, [
                'curl_errno' => $errno,
                'pinned' => $pinnedAddress,
            ]);
        }

        return new EgressResponse($status, $this->parseHeaders($rawHeaders), $responseBody, $pinnedAddress);
    }

    /**
     * Restrict libcurl to the allowed schemes, for a request and for a
     * redirect, which is never followed anyway.
     *
     * `CURLOPT_PROTOCOLS_STR` supersedes the integer bitmask and is what
     * libcurl 7.85+ wants; the bitmask is kept for older builds so this file
     * does not silently apply no restriction at all on one of them.
     *
     * @return array<int, int|string>
     */
    private function protocolOptions(EgressOptions $options): array
    {
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            // libcurl refuses an empty list, so redirects get the same list;
            // they are off anyway (CURLOPT_FOLLOWLOCATION).
            return [
                CURLOPT_PROTOCOLS_STR => implode(',', $options->allowedSchemes),
                CURLOPT_REDIR_PROTOCOLS_STR => implode(',', $options->allowedSchemes),
            ];
        }

        $mask = 0;

        foreach ($options->allowedSchemes as $scheme) {
            $mask |= match (strtolower($scheme)) {
                'https' => CURLPROTO_HTTPS,
                'http' => CURLPROTO_HTTP,
                default => 0,
            };
        }

        return [CURLOPT_PROTOCOLS => $mask, CURLOPT_REDIR_PROTOCOLS => 0];
    }

    /**
     * @param  array<string, string>  $headers
     * @return list<string>
     */
    private function formatHeaders(array $headers): array
    {
        $formatted = [];

        foreach ($headers as $name => $value) {
            // A newline in either half is header injection; there is no
            // legitimate caller, so this is a programming error, not input.
            if (preg_match('/[\r\n]/', $name.$value) === 1) {
                throw new \InvalidArgumentException('header name or value contains a line break');
            }

            $formatted[] = $name.': '.$value;
        }

        return $formatted;
    }

    /**
     * @param  list<string>  $lines
     * @return array<string, list<string>>
     */
    private function parseHeaders(array $lines): array
    {
        $headers = [];

        foreach ($lines as $line) {
            $position = strpos($line, ':');

            if ($position === false) {
                continue;   // the status line, and the blank line that ends the block
            }

            $name = strtolower(trim(substr($line, 0, $position)));
            $headers[$name][] = trim(substr($line, $position + 1));
        }

        return $headers;
    }
}
