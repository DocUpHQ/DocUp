<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Organisation;
use App\OAuth\ClientDirectory;
use App\OAuth\OAuthClient;
use App\Support\SecretToken;

/**
 * Two clients for §8.24.10's tests: a public one by Client ID Metadata
 * Document URL, and a pre-registered confidential one. Stands in for the
 * clients ticket's directory (RM-362), which fetches and approves them.
 */
final class FakeOAuthClients implements ClientDirectory
{
    public const string PUBLIC = 'https://agent.example.test/client.json';

    public const string CONFIDENTIAL = 'acme-ci';

    /** A test value, not a credential: it exists only in this file. */
    public const string CONFIDENTIAL_SECRET = 'not-a-real-secret-only-a-test-value';

    /** @var list<string> clients an installation owner has blocked */
    public array $blocked = [];

    public function find(string $clientId, Organisation $organisation): ?OAuthClient
    {
        return match ($clientId) {
            self::PUBLIC => new OAuthClient($clientId, 'Test agent', ['https://agent.example.test/callback']),
            self::CONFIDENTIAL => new OAuthClient($clientId, 'Acme CI', ['https://ci.example.test/cb'], SecretToken::hash(self::CONFIDENTIAL_SECRET)),
            default => null,
        };
    }

    public function isAllowed(string $clientId, Organisation $organisation): bool
    {
        return ! $this->isBlocked($clientId);
    }

    public function isBlocked(string $clientId): bool
    {
        return in_array($clientId, $this->blocked, true);
    }
}
