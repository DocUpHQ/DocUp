<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

/**
 * A client the authorization server knows (§8.24.11): by its Client ID
 * Metadata Document, or pre-registered by an organisation administrator.
 */
final readonly class OAuthClient
{
    /** RFC 8252 §7.3's loopback hosts, plus the name native clients commonly use for them. */
    public const array LOOPBACK_HOSTS = ['127.0.0.1', '[::1]', 'localhost'];

    /**
     * @param  string  $id  the `client_id`; a metadata document's URL, or a pre-registered id
     * @param  string  $name  what the consent screen calls it
     * @param  list<string>  $redirectUris  as registered; {@see self::redirect()} matches them
     * @param  string|null  $secretHash  a pre-registered confidential client's secret, hashed; null for a public client
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $redirectUris,
        public ?string $secretHash = null,
    ) {}

    /** Whether the client authenticates at the token endpoint. */
    public function isConfidential(): bool
    {
        return $this->secretHash !== null;
    }

    /**
     * The registered redirect a presented one names, or null.
     *
     * 🛑 Exactly as registered: no prefix, no normalisation. The one
     * exception is RFC 8252 §7.3's: a native client listens on whatever
     * loopback port was free, so the port of an `http` loopback redirect is
     * not compared.
     *
     * 🛑 The answer is built from the registration, never the presented
     * value, so what a request supplies is at most a port number.
     */
    public function redirect(string $presented): ?string
    {
        $exact = array_search($presented, $this->redirectUris, true);

        if ($exact !== false) {
            return $this->redirectUris[$exact];
        }

        $port = parse_url($presented, PHP_URL_PORT);

        if (! is_int($port)) {
            return null;
        }

        foreach ($this->redirectUris as $registered) {
            $parts = parse_url($registered);
            $host = is_array($parts) ? ($parts['host'] ?? '') : '';

            if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'http' || ! in_array($host, self::LOOPBACK_HOSTS, true)) {
                continue;
            }

            $built = $parts['scheme'].'://'.$host.':'.$port.($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');

            if (hash_equals($built, $presented)) {
                return $built;
            }
        }

        return null;
    }
}
