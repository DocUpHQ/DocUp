<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source\Hosting\Dialects;

use App\Egress\EgressResponse;
use App\Source\Hosting\HostingCall;
use App\Source\Hosting\HostingDialect;
use App\Source\Hosting\HostingRefused;
use App\Source\Hosting\HostingRejection;
use App\Source\Hosting\InstalledHook;
use App\Source\Hosting\ListedRepository;
use App\Source\Hosting\RepositoryPage;
use App\Source\Provider;

/**
 * Bitbucket Cloud (Atlassian's REST reference, read 2026-12-16).
 *
 * An API token needs the workspace, repository and webhook scopes the
 * dashboard names beside the form. An access token made for one repository or one workspace
 * reads only that, so {@see owners()} may be refused for it while the rest
 * works.
 *
 * 🛑 Repositories are listed one workspace at a time, because that is how the
 * API lists them.
 */
final readonly class BitbucketCloudHosting implements HostingDialect
{
    private const int PAGE_SIZE = 50;

    public function headers(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }

    public function owners(string $api): HostingCall
    {
        return HostingCall::get($api.'/2.0/user/workspaces', ['pagelen' => 100]);
    }

    public function readOwners(EgressResponse $response): ?array
    {
        $rows = Answers::values($response->json());

        return $rows === null ? null : Answers::names(Answers::rows(array_column($rows, 'workspace')), 'slug');
    }

    public function repositories(string $api, ?string $owner, int $page): HostingCall
    {
        if ($owner === null) {
            throw new HostingRefused(HostingRejection::OwnerRequired);
        }

        return HostingCall::get($api.'/2.0/repositories/'.$owner, [
            'pagelen' => self::PAGE_SIZE,
            'page' => $page,
            'sort' => 'full_name',
            // Only what is read. A whole entry is mostly links, and fifty of
            // them come close to §8.3.9's 256 KiB.
            'fields' => 'next,values.uuid,values.full_name,values.is_private,values.mainbranch.name,values.description',
        ]);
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
                $branch = $row['mainbranch'] ?? null;

                return ListedRepository::read(
                    provider: Provider::BitbucketCloud,
                    host: $host,
                    id: $row['uuid'] ?? null,
                    fullName: $row['full_name'] ?? null,
                    private: ($row['is_private'] ?? true) !== false,
                    defaultBranch: is_array($branch) ? $branch['name'] ?? null : null,
                    description: $row['description'] ?? null,
                );
            }, $rows),
            // That there is a next page is read. The link to it is not.
            isset($document['next']) ? (string) ($page + 1) : null,
        );
    }

    public function apiPath(string $clonePath): ?string
    {
        return substr_count($clonePath, '/') === 1 && ListedRepository::isPath($clonePath) ? $clonePath : null;
    }

    public function hooks(string $api, string $apiPath): HostingCall
    {
        return HostingCall::get($api.'/2.0/repositories/'.$apiPath.'/hooks', ['pagelen' => 100]);
    }

    public function readHooks(EgressResponse $response): ?array
    {
        return Answers::hooks(Answers::values($response->json()), 'uuid', static fn (array $row): mixed => $row['url'] ?? null);
    }

    public function createHook(string $api, string $apiPath, string $url, string $secret): HostingCall
    {
        return HostingCall::json('POST', $api.'/2.0/repositories/'.$apiPath.'/hooks', $this->hook($url, $secret));
    }

    public function updateHook(string $api, string $apiPath, InstalledHook $hook, string $url, string $secret): HostingCall
    {
        return HostingCall::json('PUT', $api.'/2.0/repositories/'.$apiPath.'/hooks/'.rawurlencode($hook->id), $this->hook($url, $secret));
    }

    public function events(): array
    {
        return ['repo:push', 'pullrequest:created', 'pullrequest:updated', 'pullrequest:fulfilled', 'pullrequest:rejected'];
    }

    /** @return array<string, mixed> */
    private function hook(string $url, string $secret): array
    {
        return ['description' => 'DocUp', 'url' => $url, 'active' => true, 'secret' => $secret, 'events' => $this->events()];
    }
}
