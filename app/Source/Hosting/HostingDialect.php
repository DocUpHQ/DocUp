<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source\Hosting;

use App\Egress\EgressResponse;
use App\Previews\Announce\Dialect;

/**
 * One provider's API for §8.3.6's webhooks and §8.3.7's lists.
 *
 * An interface per provider for the reason {@see Dialect} is one: they differ
 * in paging, in where a name is, in which events exist and in the verb that
 * edits a hook, and a `match` on all of that sends one provider another's
 * document.
 *
 * 🛑 A dialect builds requests and reads answers. It sends nothing and sees no
 * status, so the egress client, the classification of a refusal and the audit
 * trail stay in {@see ProviderHosting}.
 *
 * 🛑 No method returns a URL it read. A provider's `next` link and clone URL
 * are instructions from somebody else's server about where to send a
 * credential.
 */
interface HostingDialect
{
    /**
     * The headers that authenticate, and the version asked for.
     *
     * Separate from {@see HostingCall} so that a credential is never in a
     * value something might print.
     *
     * @return array<string, string>
     */
    public function headers(string $token): array;

    /** The organisations, workspaces or projects the credential can reach. */
    public function owners(string $api): HostingCall;

    /**
     * Their names.
     *
     * @return list<string>|null null when the answer is not the one expected
     */
    public function readOwners(EgressResponse $response): ?array;

    /**
     * One page of repositories.
     *
     * @param  string|null  $owner  one of {@see readOwners()}'s, or null for all
     * @param  int  $page  counted from one
     *
     * @throws HostingRefused when the provider needs an owner and has none
     */
    public function repositories(string $api, ?string $owner, int $page): HostingCall;

    /**
     * The repositories in that page.
     *
     * @param  string  $host  the credential's host
     * @param  int  $page  the page that was asked for
     * @return RepositoryPage|null null when the answer is not the one expected
     */
    public function readRepositories(EgressResponse $response, string $host, int $page): ?RepositoryPage;

    /**
     * The path this API knows a repository by, from the path git clones.
     *
     * @return string|null null when it cannot be one of this provider's
     */
    public function apiPath(string $clonePath): ?string;

    /** The webhooks a repository has. */
    public function hooks(string $api, string $apiPath): HostingCall;

    /**
     * Those webhooks.
     *
     * @return list<InstalledHook>|null null when the answer is not the one expected
     */
    public function readHooks(EgressResponse $response): ?array;

    /** Add DocUp's webhook. */
    public function createHook(string $api, string $apiPath, string $url, string $secret): HostingCall;

    /** Put DocUp's webhook back as it should be, without adding another. */
    public function updateHook(string $api, string $apiPath, InstalledHook $hook, string $url, string $secret): HostingCall;

    /**
     * The events DocUp reads, by the provider's own names.
     *
     * @return list<string>
     */
    public function events(): array;
}
