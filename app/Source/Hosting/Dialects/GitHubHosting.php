<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source\Hosting\Dialects;

use App\Egress\EgressResponse;
use App\Source\Hosting\HostingCall;
use App\Source\Hosting\HostingDialect;
use App\Source\Hosting\InstalledHook;
use App\Source\Hosting\ListedRepository;
use App\Source\Hosting\RepositoryPage;
use App\Source\Provider;

/**
 * GitHub.com and GitHub Enterprise Server.
 *
 * A fine-grained token needs the repository permission "Webhooks: write" to
 * install a webhook (GitHub's REST reference, read 2026-12-16), and a classic
 * one `admin:repo_hook`.
 */
final readonly class GitHubHosting implements HostingDialect
{
    /**
     * 🛑 30, not the 100 the API allows. One repository is about 6 KB of JSON
     * here, and §8.3.9's client refuses an answer over 256 KiB.
     */
    private const int PAGE_SIZE = 30;

    public function headers(string $token): array
    {
        return [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
        ];
    }

    public function owners(string $api): HostingCall
    {
        return HostingCall::get($api.'/user/orgs', ['per_page' => 100]);
    }

    public function readOwners(EgressResponse $response): ?array
    {
        return Answers::names(Answers::rows($response->json()), 'login');
    }

    public function repositories(string $api, ?string $owner, int $page): HostingCall
    {
        // `full_name` is a stable order, so a page does not repeat or skip one
        // because somebody pushed between two requests.
        return HostingCall::get(
            $owner === null ? $api.'/user/repos' : $api.'/orgs/'.$owner.'/repos',
            ['sort' => 'full_name', 'per_page' => self::PAGE_SIZE, 'page' => $page],
        );
    }

    public function readRepositories(EgressResponse $response, string $host, int $page): ?RepositoryPage
    {
        $rows = Answers::rows($response->json());

        if ($rows === null) {
            return null;
        }

        return RepositoryPage::of(
            array_map(static fn (array $row): ?ListedRepository => ListedRepository::read(
                provider: Provider::GitHub,
                host: $host,
                id: $row['id'] ?? null,
                fullName: $row['full_name'] ?? null,
                // Said to be private unless the provider says it is not.
                private: ($row['private'] ?? true) !== false,
                archived: ($row['archived'] ?? false) === true,
                defaultBranch: $row['default_branch'] ?? null,
                description: $row['description'] ?? null,
            ), $rows),
            count($rows) < self::PAGE_SIZE ? null : (string) ($page + 1),
        );
    }

    public function apiPath(string $clonePath): ?string
    {
        return substr_count($clonePath, '/') === 1 && ListedRepository::isPath($clonePath) ? $clonePath : null;
    }

    public function hooks(string $api, string $apiPath): HostingCall
    {
        return HostingCall::get($api.'/repos/'.$apiPath.'/hooks', ['per_page' => 100]);
    }

    public function readHooks(EgressResponse $response): ?array
    {
        return Answers::hooks(Answers::rows($response->json()), 'id', static function (array $row): mixed {
            $config = $row['config'] ?? null;

            return is_array($config) ? $config['url'] ?? null : null;
        });
    }

    public function createHook(string $api, string $apiPath, string $url, string $secret): HostingCall
    {
        return HostingCall::json('POST', $api.'/repos/'.$apiPath.'/hooks', ['name' => 'web', ...$this->hook($url, $secret)]);
    }

    public function updateHook(string $api, string $apiPath, InstalledHook $hook, string $url, string $secret): HostingCall
    {
        return HostingCall::json('PATCH', $api.'/repos/'.$apiPath.'/hooks/'.rawurlencode($hook->id), $this->hook($url, $secret));
    }

    public function events(): array
    {
        return ['push', 'pull_request'];
    }

    /** @return array<string, mixed> */
    private function hook(string $url, string $secret): array
    {
        return [
            'active' => true,
            'events' => $this->events(),
            // 🛑 `json`: the default is a form post, whose body is not the
            // document §8.19.3's parser reads.
            'config' => ['url' => $url, 'content_type' => 'json', 'secret' => $secret, 'insecure_ssl' => '0'],
        ];
    }
}
