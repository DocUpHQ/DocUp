<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Http\Middleware\AuthenticateApiToken;
use App\Models\ApiToken;
use App\Models\ComponentSource;
use App\Models\Repository;
use App\Models\RepositoryCredential;
use App\Models\VersionPreview;
use App\Previews\PreviewVersions;
use App\Source\GitUrlPolicy;
use App\Source\Provider;
use App\Source\RepositoryConnector;
use App\Webhooks\WebhookProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Source repositories (§8.3, §8.19.1).
 *
 * 🛑 **Every refusal here comes from {@see GitUrlPolicy}, through
 * {@see RepositoryConnector::connect()}, and this controller adds none.** §8.3.4
 * is the SSRF boundary — protocol allowlist, address classification, the
 * §14.2 leak register's entries about git remotes — and a controller that
 * pre-validated the URL would be a second opinion about what a safe remote is.
 * The one that is wrong is the one somebody updates.
 *
 * 🛑 A token is deliberately **not** accepted here. §8.5.7 keeps credentials in
 * the sealed vault with a write path of their own, which is
 * {@see RepositoryCredentialController}. Connecting a private repository is two
 * calls, and this one takes the first one's identifier.
 */
final class RepositoryController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * @param  RepositoryConnector  $connector  connects a repository once (§8.3.2)
     * @param  WebhookProvisioner  $webhooks  sets up its webhook (§8.3.6)
     */
    public function __construct(
        private readonly RepositoryConnector $connector,
        private readonly WebhookProvisioner $webhooks,
    ) {}

    /** The token's organisation's source repositories (§8.3). */
    public function index(Request $request): JsonResponse
    {
        /** @var list<Repository> $repositories */
        $repositories = array_values(Repository::query()->orderBy('normalised_url')->get()->all());

        return new JsonResponse([
            'data' => array_map(fn (Repository $r): array => Presenter::repository($r), $repositories),
        ]);
    }

    /**
     * Connect a repository (§8.3.4, §8.3.8), and set up its webhook where the
     * credential permits (§8.3.6).
     *
     * `webhook_state` says how that went. The signing secret is not in this
     * answer: {@see RepositoryWebhookController} gives the manual steps, and
     * makes a secret to paste when it is asked for a new one.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
            /*
             * The provider may be stated, and is otherwise inferred from the
             * host. Stated explicitly for a self-hosted GitLab or Gitea, whose
             * hostname tells you nothing — §8.3.2's case.
             */
            'provider' => ['sometimes', 'string'],
            'provider_repo_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'submodules_enabled' => ['sometimes', 'boolean'],
            'credential_id' => ['sometimes', 'nullable', 'string', 'max:36'],
        ]);

        $provider = null;

        if (isset($validated['provider'])) {
            $provider = Provider::tryFrom((string) $validated['provider']);

            if ($provider === null) {
                /*
                 * 422 with the permitted set, rather than silently inferring.
                 * A typo in `provider` would otherwise produce a repository
                 * whose webhook signatures are verified with the wrong scheme
                 * (§8.19.3), which fails at the first delivery and looks like
                 * a provider problem.
                 */
                return new JsonResponse([
                    'error' => 'source.provider_unknown',
                    'permitted' => array_map(static fn (Provider $p): string => $p->value, Provider::cases()),
                ], 422);
            }
        }

        $token = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);

        if (! $token instanceof ApiToken) {
            abort(401);
        }

        $repository = $this->connector->connect(
            organisationId: $token->organisation_id,
            url: (string) $validated['url'],
            provider: $provider,
            providerRepoId: isset($validated['provider_repo_id'])
                ? (string) $validated['provider_repo_id']
                : null,
            // Another organisation's credential is a 404, as any row of its is.
            credential: isset($validated['credential_id'])
                ? $this->locate(RepositoryCredential::class, (string) $validated['credential_id'])
                : null,
            submodulesEnabled: (bool) ($validated['submodules_enabled'] ?? false),
            actorId: $this->actor($request),
        );

        $this->webhooks->afterConnecting($repository, $this->actor($request));

        return new JsonResponse(['data' => Presenter::repository($repository)], 201);
    }

    /** One source repository (§8.3). */
    public function show(Request $request, string $repository): JsonResponse
    {
        return new JsonResponse(['data' => Presenter::repository($this->locate(Repository::class, $repository))]);
    }

    /**
     * Disconnect a repository (§8.3).
     *
     * 🛑 Refused while a component source still reads from it. A repository
     * deleted from under a source leaves §8.5's collect stage with a source
     * whose remote is gone — which fails every build of every component using
     * it, at build time, with a message about a missing row rather than about
     * the decision somebody made here.
     */
    public function destroy(Request $request, string $repository): JsonResponse
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($request, $repository): JsonResponse {
            $resolved = $this->locate(Repository::class, $repository);

            $sources = ComponentSource::query()->where('repository_id', $resolved->id)->count();

            if ($sources > 0) {
                return new JsonResponse([
                    'error' => 'source.still_in_use',
                    'component_sources' => $sources,
                ], 422);
            }

            /*
             * 🛑 Its pull requests can send no closure after this, so their
             * open previews close now rather than stay public for ever
             * (RM-792, B18-15).
             */
            foreach (VersionPreview::query()->where('repository_id', $resolved->id)->where('state', 'open')->get() as $preview) {
                app(PreviewVersions::class)->close($preview);
            }

            $resolved->delete();

            Audit::record(
                action: 'repository.disconnected',
                actorType: ActorType::User,
                organisationId: $resolved->organisation_id,
                actorId: $this->actor($request),
                subjectType: 'repository',
                subjectId: $resolved->id,
                payload: ['normalised_url' => $resolved->normalised_url],
            );

            return new JsonResponse(null, 204);
        });
    }
}
