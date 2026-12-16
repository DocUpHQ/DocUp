<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Source;

use App\Source\Provider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Where each provider's API is, and the name git uses beside a token (§8.3.1). */
final class ProviderTest extends TestCase
{
    /** The API's address, from the host DocUp stored. */
    #[DataProvider('apis')]
    public function test_each_provider_has_its_api(Provider $provider, string $host, ?string $expected): void
    {
        $this->assertSame($expected, $provider->apiBase($host));
    }

    /** @return iterable<string, array{0: Provider, 1: string, 2: string|null}> */
    public static function apis(): iterable
    {
        yield 'GitHub' => [Provider::GitHub, 'github.com', 'https://api.github.com'];
        yield 'GitHub Enterprise Server' => [Provider::GitHub, 'git.example.org', 'https://git.example.org/api/v3'];
        yield 'GitLab' => [Provider::GitLab, 'gitlab.com', 'https://gitlab.com'];
        yield 'Bitbucket Cloud' => [Provider::BitbucketCloud, 'bitbucket.org', 'https://api.bitbucket.org'];
        yield 'Bitbucket Server' => [Provider::BitbucketServer, 'git.example.org', 'https://git.example.org'];
        yield 'Gitea' => [Provider::Gitea, 'git.example.org', 'https://git.example.org/api/v1'];
        yield 'Forgejo' => [Provider::Forgejo, 'git.example.org', 'https://git.example.org/api/v1'];
        yield 'any other git server' => [Provider::Generic, 'git.example.org', null];
        yield 'no host' => [Provider::GitHub, '', null];
    }

    /** Bitbucket and GitLab refuse a token under another provider's name. */
    public function test_each_provider_has_its_git_username(): void
    {
        $this->assertSame('x-access-token', Provider::GitHub->gitUsername());
        $this->assertSame('x-token-auth', Provider::BitbucketCloud->gitUsername());
        $this->assertSame('x-token-auth', Provider::BitbucketServer->gitUsername());
        $this->assertSame('oauth2', Provider::GitLab->gitUsername());
        $this->assertSame('x-access-token', Provider::Gitea->gitUsername());
    }
}
