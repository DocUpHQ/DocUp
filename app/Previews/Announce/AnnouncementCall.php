<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews\Announce;

use App\Previews\PreviewAnnouncer;

/**
 * One outbound request a dialect wants made (§8.20.5).
 *
 * 🛑 Described rather than performed. A dialect returns these and never
 * holds the egress client, so every byte DocUp sends to a provider's API
 * passes through one place — {@see PreviewAnnouncer} — which
 * is where the rate-limit degradation, the audit write and the
 * never-fail-a-build guarantee live. A dialect that made its own calls would
 * be a second place that decides what a 429 means, and §8.20.5's whole
 * difficulty is that one of them would get it wrong.
 */
final readonly class AnnouncementCall
{
    /**
     * @param  string  $method  an HTTP verb; PATCH and PUT both appear
     * @param  array<string, string>  $headers  never including authorisation; see {@see Dialect::authorise()}
     * @param  bool  $yieldsCommentRef  true for the call whose response names a comment
     */
    public function __construct(
        public string $method,
        public string $url,
        public string $body,
        public array $headers = [],
        public bool $yieldsCommentRef = false,
    ) {}

    /**
     * A JSON-bodied call.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws \JsonException when the payload cannot be encoded
     */
    public static function json(
        string $method,
        string $url,
        array $payload,
        bool $yieldsCommentRef = false,
    ): self {
        return new self(
            method: $method,
            url: $url,
            body: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            headers: ['Content-Type' => 'application/json'],
            yieldsCommentRef: $yieldsCommentRef,
        );
    }
}
