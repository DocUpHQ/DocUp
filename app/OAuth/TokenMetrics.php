<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Metrics\MetricStore;
use App\Metrics\Sli;

/**
 * §8.24.18's count of tokens issued and refused.
 *
 * The grant type is the request's own word for itself, so one that is not a
 * grant DocUp offers is counted as `other`.
 */
final readonly class TokenMetrics
{
    /** The request's word for a grant, and the label it is counted under. */
    private const array GRANTS = [
        'authorization_code' => 'authorization_code',
        'refresh_token' => 'refresh_token',
        IdentityAssertions::GRANT_TYPE => 'jwt_bearer',
    ];

    private const string OTHER = 'other';

    /** @param  MetricStore  $store  where counts are kept between scrapes */
    public function __construct(private MetricStore $store) {}

    /** Count a token pair issued. */
    public function issued(string $grantType): void
    {
        $this->count($grantType, 'issued');
    }

    /** Count a token request refused. */
    public function refused(string $grantType): void
    {
        $this->count($grantType, 'refused');
    }

    /** @return list<array<string, string>> every label set {@see Sli::AgentTokens} can carry */
    public static function labels(): array
    {
        $sets = [];

        foreach ([...array_values(self::GRANTS), self::OTHER] as $grant) {
            foreach (['issued', 'refused'] as $outcome) {
                $sets[] = ['grant_type' => $grant, 'outcome' => $outcome];
            }
        }

        return $sets;
    }

    private function count(string $grantType, string $outcome): void
    {
        $this->store->increment(Sli::AgentTokens, [
            'grant_type' => self::GRANTS[$grantType] ?? self::OTHER,
            'outcome' => $outcome,
        ]);
    }
}
