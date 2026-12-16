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
 * Bitbucket Data Center and Server, whose API is not Bitbucket Cloud's.
 *
 * An HTTP access token needs "Repository admin" to install a webhook. An owner
 * here is a project, named by its key.
 */
final readonly class BitbucketServerHosting implements HostingDialect
{
    private const int PAGE_SIZE = 50;

    private const string BASE = '/rest/api/1.0';

    public function headers(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }

    public function owners(string $api): HostingCall
    {
        return HostingCall::get($api.self::BASE.'/projects', ['limit' => 100]);
    }

    public function readOwners(EgressResponse $response): ?array
    {
        return Answers::names(Answers::values($response->json()), 'key');
    }

    public function repositories(string $api, ?string $owner, int $page): HostingCall
    {
        return HostingCall::get(
            $api.self::BASE.($owner === null ? '/repos' : '/projects/'.$owner.'/repos'),
            ['limit' => self::PAGE_SIZE, 'start' => ($page - 1) * self::PAGE_SIZE],
        );
    }

    public function readRepositories(EgressResponse $response, string $host, int $page): ?RepositoryPage
    {
        $document = $response->json();
        $rows = Answers::values($document);

        if ($rows === null) {
            return null;
        }

        return RepositoryPage::of(
            array_map(static function (array $row) use ($host): ?ListedRepository {
                $project = $row['project'] ?? null;
                $key = is_array($project) ? $project['key'] ?? null : null;
                $slug = $row['slug'] ?? null;

                if (! is_string($key) || ! is_string($slug)) {
                    return null;
                }

                return ListedRepository::read(
                    provider: Provider::BitbucketServer,
                    host: $host,
                    id: $row['id'] ?? null,
                    fullName: $key.'/'.$slug,
                    private: ($row['public'] ?? false) !== true,
                    archived: ($row['archived'] ?? false) === true,
                    description: $row['description'] ?? null,
                    clonePath: 'scm/'.$key.'/'.$slug,
                );
            }, $rows),
            ($document['isLastPage'] ?? true) === false ? (string) ($page + 1) : null,
        );
    }

    /** `scm/KEY/slug` over HTTPS and `KEY/slug` over SSH are one repository. */
    public function apiPath(string $clonePath): ?string
    {
        $segments = explode('/', $clonePath);

        if (count($segments) === 3 && $segments[0] === 'scm') {
            array_shift($segments);
        }

        if (count($segments) !== 2 || ! ListedRepository::isPath(implode('/', $segments))) {
            return null;
        }

        return 'projects/'.$segments[0].'/repos/'.$segments[1];
    }

    public function hooks(string $api, string $apiPath): HostingCall
    {
        return HostingCall::get($api.self::BASE.'/'.$apiPath.'/webhooks', ['limit' => 100]);
    }

    public function readHooks(EgressResponse $response): ?array
    {
        return Answers::hooks(Answers::values($response->json()), 'id', static fn (array $row): mixed => $row['url'] ?? null);
    }

    public function createHook(string $api, string $apiPath, string $url, string $secret): HostingCall
    {
        return HostingCall::json('POST', $api.self::BASE.'/'.$apiPath.'/webhooks', $this->hook($url, $secret));
    }

    public function updateHook(string $api, string $apiPath, InstalledHook $hook, string $url, string $secret): HostingCall
    {
        return HostingCall::json('PUT', $api.self::BASE.'/'.$apiPath.'/webhooks/'.rawurlencode($hook->id), $this->hook($url, $secret));
    }

    public function events(): array
    {
        return ['repo:refs_changed', 'pr:opened', 'pr:from_ref_updated', 'pr:merged', 'pr:declined', 'pr:deleted'];
    }

    /** @return array<string, mixed> */
    private function hook(string $url, string $secret): array
    {
        return ['name' => 'DocUp', 'url' => $url, 'active' => true, 'events' => $this->events(), 'configuration' => ['secret' => $secret]];
    }
}
