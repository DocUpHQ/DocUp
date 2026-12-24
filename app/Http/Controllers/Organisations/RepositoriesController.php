<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Builds\Sandbox\SandboxPolicy;
use App\Http\Controllers\Organisations\Concerns\AuthorisesRepositories;
use App\Http\Controllers\Organisations\Concerns\ShowsWebhookSetup;
use App\Http\Responses\OneTimeSecrets;
use App\Models\Repository;
use App\Models\RepositoryCredential;
use App\Source\Hosting\HostingRefused;
use App\Source\Hosting\HostingRejection;
use App\Source\Hosting\ListedRepository;
use App\Source\Hosting\ProviderHosting;
use App\Source\Provider;
use App\Source\RepositoryConnector;
use App\Source\SourceRefused;
use App\Source\SourceRejection;
use App\Webhooks\WebhookProvisioner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The organisation's repositories: the accounts they are read with, what those
 * accounts can reach, and each one's webhook (§8.3.3, §8.3.6, §8.3.7).
 *
 * Every write calls the service the API calls, so the two refuse the same
 * things with the same reasons.
 */
final class RepositoriesController
{
    use AuthorisesRepositories;
    use ShowsWebhookSetup;

    /**
     * @param  ProviderHosting  $hosting  asks a provider what an account can reach
     * @param  RepositoryConnector  $connector  connects a repository once (§8.3.2)
     * @param  WebhookProvisioner  $webhooks  sets up its webhook
     */
    public function __construct(
        private readonly ProviderHosting $hosting,
        private readonly RepositoryConnector $connector,
        private readonly WebhookProvisioner $webhooks,
    ) {}

    /** The page, with one account's repositories when `?account=` names it. */
    public function index(Request $request): Response
    {
        [, $organisation] = $this->authoriseRepositories($request);

        $accounts = RepositoryCredential::query()->orderBy('display_name')->get();
        $account = $accounts->first(static fn (RepositoryCredential $a): bool => $a->uuid === $request->query('account'));

        return OneTimeSecrets::on(Inertia::render('Organisations/Repositories', [
            'organisation' => ['slug' => $organisation->slug, 'name' => $organisation->name],
            'accounts' => $accounts->map(static fn (RepositoryCredential $a): array => [
                'id' => $a->uuid,
                'name' => $a->display_name,
                'provider' => $a->provider->value,
                'host' => $a->provider_host,
                'can_browse' => ProviderHosting::dialectFor($a->provider) !== null,
            ])->values()->all(),
            'repositories' => Repository::query()->orderBy('normalised_url')->get()
                ->map(static fn (Repository $r): array => [
                    'id' => $r->uuid,
                    'name' => $r->normalised_url,
                    'webhook_state' => $r->webhook_state,
                ])->values()->all(),
            'providers' => array_map(static fn (Provider $p): array => [
                'id' => $p->value,
                'name' => $p->label(),
                'usual_host' => $p->canonicalHost(),
                'fixed_host' => $p === Provider::BitbucketCloud,
            ], array_filter(Provider::cases(), static fn (Provider $p): bool => $p !== Provider::Generic)),
            'browse' => $account === null ? null : $this->browse($account, $request),
            // §8.1.7: a repository connected here is never built while this is false.
            'builds_enabled' => SandboxPolicy::fromConfig()->buildsEnabled,
            'status' => $request->session()->get('status'),
            // §9.5.2: the page's copy comes from the message file (RM-71).
            't' => __('dashboard.repositories'),
        ]), ['webhook' => $request->session()->get('repositories.webhook')]);
    }

    /** Connect a repository, and set up its webhook where the account permits. */
    public function store(Request $request): RedirectResponse
    {
        [$actor, $organisation] = $this->authoriseRepositories($request);

        $validated = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
            'account' => ['nullable', 'uuid'],
            'provider_repo_id' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $repository = $this->connector->connect(
                organisationId: $organisation->id,
                url: (string) $validated['url'],
                providerRepoId: isset($validated['provider_repo_id']) ? (string) $validated['provider_repo_id'] : null,
                // Scoped to the organisation, so another one's is a 404.
                credential: isset($validated['account'])
                    ? RepositoryCredential::query()->whereUuid((string) $validated['account'])->firstOrFail()
                    : null,
                actorId: $actor->id,
            );
        } catch (SourceRefused $refused) {
            // RM-793 (B15-8): the reused address says what happened and what to do, not only its code.
            $message = $refused->rejection === SourceRejection::AddressReused
                ? __('dashboard.repositories.address_reused', ['code' => $refused->identifier()])
                : __('dashboard.repositories.address_refused', ['code' => $refused->identifier()]);

            return back()->withErrors(['url' => $message]);
        }

        return $this->showing($repository, $this->webhooks->afterConnecting($repository, $actor->id), 'repository_connected');
    }

    /**
     * What an account can reach. A provider's refusal is part of the page: the
     * rest of it, removing the account included, has to keep working.
     *
     * @return array<string, mixed>
     */
    private function browse(RepositoryCredential $account, Request $request): array
    {
        $shown = ['account' => $account->uuid, 'owner' => null, 'next' => null, 'left_out' => 0, 'left_out_label' => null, 'repositories' => null, 'refusal' => null];

        try {
            // Null offers a field to type in: a token made for one workspace
            // may be refused the list of them and read that one.
            $shown['owners'] = $this->hosting->owners($account);
        } catch (HostingRefused) {
            $shown['owners'] = null;
        }

        try {
            $asked = $request->validate([
                'owner' => ['nullable', 'alpha_dash:ascii', 'max:128'],
                'cursor' => ['nullable', 'digits_between:1,4'],
            ]);
        } catch (ValidationException) {
            // Shown on the page rather than redirected: this is a page
            // somebody opened, and there is no form to send them back to.
            $shown['needs_owner'] = false;
            $shown['refusal'] = (new HostingRefused(HostingRejection::BadRequest))->userMessage();

            return $shown;
        }

        $shown['owner'] = isset($asked['owner']) ? (string) $asked['owner'] : null;

        try {
            $page = $this->hosting->repositories(
                $account,
                $shown['owner'],
                isset($asked['cursor']) ? (string) $asked['cursor'] : null,
            );
        } catch (HostingRefused $refused) {
            $shown['needs_owner'] = $refused->rejection === HostingRejection::OwnerRequired;
            $shown['refusal'] = $refused->userMessage();

            return $shown;
        }

        $connected = Repository::query()
            ->where('provider', $account->provider)
            ->where('provider_host', $account->provider_host)
            ->pluck('provider_repo_id')
            ->all();

        $shown['needs_owner'] = false;
        $shown['next'] = $page->next;
        $shown['left_out'] = $page->refused;
        $shown['left_out_label'] = $page->refused > 0 ? trans_choice('dashboard.repositories.left_out', $page->refused, ['count' => $page->refused]) : null;
        $shown['repositories'] = array_map(
            static fn (ListedRepository $r): array => [
                'id' => $r->id,
                'name' => $r->fullName,
                'url' => $r->cloneUrl,
                'private' => $r->private,
                'archived' => $r->archived,
                'description' => $r->description,
                'connected' => in_array($r->id, $connected, true),
            ],
            $page->repositories,
        );

        return $shown;
    }
}
