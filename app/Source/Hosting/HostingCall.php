<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source\Hosting;

/**
 * One request to a provider's API, before the credential is added.
 *
 * 🛑 The credential is never in here, for the reason
 * {@see HostingDialect::headers()} gives: this value is what a test prints and
 * an exception may carry.
 */
final readonly class HostingCall
{
    /**
     * @param  string  $method  the HTTP method
     * @param  string  $url  built by DocUp, never copied from a response
     * @param  string|null  $body  a JSON document, for a call that writes
     */
    private function __construct(
        public string $method,
        public string $url,
        public ?string $body = null,
    ) {}

    /**
     * A read.
     *
     * @param  array<string, string|int>  $query
     */
    public static function get(string $url, array $query): self
    {
        return new self('GET', $url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * A write, with a JSON body.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws \JsonException when the payload cannot be encoded
     */
    public static function json(string $method, string $url, array $payload): self
    {
        return new self($method, $url, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
