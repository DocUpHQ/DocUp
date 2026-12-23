<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source\Hosting;

use App\Credentials\CredentialVault;
use App\Egress\EgressRefused;
use App\Egress\EgressResponse;
use App\Egress\HardenedEgressClient;
use App\Models\RepositoryCredential;
use App\Previews\Announce\RateLimit;
use App\Source\Hosting\Dialects\Answers;
use App\Source\Hosting\Dialects\BitbucketCloudHosting;
use App\Source\Hosting\Dialects\BitbucketServerHosting;
use App\Source\Hosting\Dialects\GitHubHosting;
use App\Source\Provider;

/**
 * What a connected credential can reach, and the one place its provider's API
 * is asked (§8.3.6, §8.3.7).
 *
 * 🛑 Every request goes through {@see HardenedEgressClient} (§8.3.9) to the
 * host the credential was stored for. Nothing a caller or a provider supplies
 * chooses the host: an owner is one path segment, a page is a number, and a
 * repository's path has passed {@see HostingDialect::apiPath()}.
 */
final readonly class ProviderHosting
{
    /**
     * @param  HardenedEgressClient  $egress  the only way out (§4.3/7)
     * @param  CredentialVault  $vault  opens a credential, and records that it did
     */
    public function __construct(
        private HardenedEgressClient $egress,
        private CredentialVault $vault,
    ) {}

    /** The client for a provider's API, or null when DocUp has none. */
    public static function dialectFor(Provider $provider): ?HostingDialect
    {
        return match ($provider) {
            Provider::GitHub => new GitHubHosting,
            Provider::BitbucketCloud => new BitbucketCloudHosting,
            Provider::BitbucketServer => new BitbucketServerHosting,
            default => null,
        };
    }

    /**
     * The events a repository's webhook must send, by the provider's own names.
     *
     * 🛑 For every provider, with an API client or not (RM-588, §8.3.6).
     * GitLab, Gitea and Forgejo are set up by hand from DocUp's steps, which
     * named no events, so a GitLab hook was made without "Tag push events":
     * the first branch push confirmed it, polling stopped, and no tag ever
     * became a version. Empty only for a generic server, whose events DocUp
     * cannot name.
     *
     * @return list<string>
     */
    public static function eventsFor(Provider $provider): array
    {
        return self::dialectFor($provider)?->events() ?? match ($provider) {
            Provider::GitLab => ['Push events', 'Tag push events', 'Merge request events'],
            Provider::Gitea, Provider::Forgejo => ['Push', 'Create', 'Delete', 'Pull Request'],
            default => [],
        };
    }

    /**
     * The organisations, workspaces or projects a credential can reach.
     *
     * @return list<string>
     *
     * @throws HostingRefused
     */
    public function owners(RepositoryCredential $credential): array
    {
        [$dialect, $api, $headers] = $this->open($credential);

        return $dialect->readOwners($this->send($credential, $dialect->owners($api), $headers))
            ?? throw new HostingRefused(HostingRejection::UnexpectedAnswer, $credential->provider_host);
    }

    /**
     * One page of the repositories a credential can reach.
     *
     * @param  string|null  $owner  one of {@see owners()}'s, or null for all
     * @param  string|null  $cursor  {@see RepositoryPage::$next}, or null for the first page
     *
     * @throws HostingRefused
     */
    public function repositories(RepositoryCredential $credential, ?string $owner = null, ?string $cursor = null): RepositoryPage
    {
        // Refused before the credential is opened, so a malformed question
        // costs neither a request nor a line in the audit log.
        if (($cursor !== null && preg_match('/^[1-9][0-9]{0,3}$/D', $cursor) !== 1) || ($owner !== null && ! Answers::isOwner($owner))) {
            throw new HostingRefused(HostingRejection::BadRequest);
        }

        $page = (int) ($cursor ?? 1);
        [$dialect, $api, $headers] = $this->open($credential);
        $response = $this->send($credential, $dialect->repositories($api, $owner, $page), $headers);

        return $dialect->readRepositories($response, $credential->provider_host, $page)
            ?? throw new HostingRefused(HostingRejection::UnexpectedAnswer, $credential->provider_host);
    }

    /**
     * Give a repository DocUp's webhook, once (§8.3.6).
     *
     * A hook that already delivers to this URL is updated and not joined by a
     * second. The URL names the integration, so it is the same on every call.
     *
     * @param  string  $clonePath  the repository's path, without its host
     * @return bool true when the hook was added, false when one was there
     *
     * @throws HostingRefused
     */
    public function installHook(RepositoryCredential $credential, string $clonePath, string $url, #[\SensitiveParameter] string $secret): bool
    {
        [$dialect, $api, $headers] = $this->open($credential);

        $path = $dialect->apiPath($clonePath)
            ?? throw new HostingRefused(HostingRejection::ProviderUnsupported, $credential->provider_host);

        $installed = $dialect->readHooks($this->send($credential, $dialect->hooks($api, $path), $headers))
            ?? throw new HostingRefused(HostingRejection::UnexpectedAnswer, $credential->provider_host);

        foreach ($installed as $hook) {
            if ($hook->url === $url) {
                $this->send($credential, $dialect->updateHook($api, $path, $hook, $url, $secret), $headers);

                return false;
            }
        }

        $this->send($credential, $dialect->createHook($api, $path, $url, $secret), $headers);

        return true;
    }

    /**
     * @return array{0: HostingDialect, 1: string, 2: array<string, string>}
     *
     * @throws HostingRefused before anything is sent
     */
    private function open(RepositoryCredential $credential): array
    {
        $dialect = self::dialectFor($credential->provider);
        $api = $credential->provider->apiBase($credential->provider_host);

        if ($dialect === null || $api === null) {
            throw new HostingRefused(HostingRejection::ProviderUnsupported, $credential->provider_host);
        }

        $token = $this->vault->apiToken($credential)
            ?? throw new HostingRefused(HostingRejection::NoApiToken, $credential->provider_host);

        return [$dialect, $api, $dialect->headers($token->reveal()) + ['User-Agent' => 'DocUp']];
    }

    /**
     * @param  array<string, string>  $headers
     *
     * @throws HostingRefused on any answer but a 2xx
     */
    private function send(RepositoryCredential $credential, HostingCall $call, array $headers): EgressResponse
    {
        if ($call->body !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        try {
            $response = $this->egress->request($call->method, $call->url, $headers, $call->body);
        } catch (EgressRefused) {
            throw new HostingRefused(HostingRejection::Unreachable, $credential->provider_host);
        }

        if ($response->successful()) {
            return $response;
        }

        throw new HostingRefused(match (true) {
            // First, because GitHub's rate limit can be a 403 as well.
            RateLimit::describes($response) => HostingRejection::RateLimited,
            $response->status === 401 => HostingRejection::Unauthorised,
            in_array($response->status, [403, 404], true) => HostingRejection::Forbidden,
            in_array($response->status, [400, 409, 422], true) => HostingRejection::Rejected,
            default => HostingRejection::UnexpectedAnswer,
        }, $credential->provider_host, $response->status);
    }
}
