<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Audit;

/**
 * What an audit payload may show once it leaves the chain (§8.22.5).
 *
 * 🛑 RM-515. Until this release `webhook.endpoint.created` recorded the whole
 * destination address, and a Slack or Teams incoming-hook address is itself
 * the credential that posts to the channel (ADR 0016, RM-326). The chain is
 * insert-only, so those rows cannot be changed; they are reduced to the host
 * wherever a person or a token reads them. New rows record the host and a
 * fingerprint, never the address.
 *
 * An audit export ({@see AuditExporter}) is the one place the stored payload
 * leaves unchanged, because its hashes must still verify against it. The
 * operator guide tells operators to replace any chat hook created before.
 */
final class AuditPayloads
{
    /** Actions whose payload carried an outgoing webhook's full address. */
    private const array ADDRESS_ACTIONS = ['webhook.endpoint.created'];

    /**
     * The payload as a reader may see it.
     *
     * @param  string  $action  the event's action
     * @param  array<array-key, mixed>  $payload  the stored payload, decoded
     * @return array<array-key, mixed>
     */
    public static function forReader(string $action, array $payload): array
    {
        if (in_array($action, self::ADDRESS_ACTIONS, true) && is_string($payload['url'] ?? null)) {
            $payload['host'] = self::host($payload['url']);
            unset($payload['url']);
        }

        return $payload;
    }

    /**
     * What `webhook.endpoint.created` records about an address.
     *
     * The host is what an incident responder needs ("our events went to this
     * host"); the fingerprint tells two endpoints on one host apart and can be
     * matched against an address somebody already holds, and reveals nothing
     * to somebody who does not.
     *
     * @param  string  $url  the destination address
     * @return array{host: string, url_fingerprint: string}
     *
     * @throws Exceptions\AuditKeyMissing when no audit key is configured
     */
    public static function destination(string $url): array
    {
        return [
            'host' => self::host($url),
            'url_fingerprint' => substr(hash_hmac('sha256', 'webhook-url|'.$url, Audit::key()), 0, 16),
        ];
    }

    private static function host(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : '(unreadable)';
    }
}
