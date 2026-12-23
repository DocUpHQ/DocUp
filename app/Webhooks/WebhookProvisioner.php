<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Repository;
use App\Models\RepositoryCredential;
use App\Models\WebhookIntegration;
use App\Source\Hosting\HostingRefused;
use App\Source\Hosting\HostingRejection;
use App\Source\Hosting\ProviderHosting;
use App\Source\RepositoryUrl;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\DB;

/**
 * Gives a repository its webhook at the provider, and says what is left to do
 * when it cannot (§8.3.6).
 *
 * 🛑 "MUST re-provision idempotently without creating duplicates." Three
 * things hold that together: the webhook's address names the integration,
 * which a repository has one of; {@see ProviderHosting::installHook()} looks
 * for that address before it adds one; and the lock below keeps two people
 * from both finding it missing.
 *
 * 🛑 Running it again keeps the secret the provider already has. A new one is
 * made only when it is asked for, because a webhook somebody added by hand
 * holds a copy that DocUp cannot change.
 */
final readonly class WebhookProvisioner
{
    /** Longer than the three requests take at §8.3.9's timeout. */
    private const int LOCK_SECONDS = 60;

    /**
     * @param  IntegrationSecrets  $secrets  creates and opens the signing secret
     * @param  ProviderHosting  $hosting  asks the provider's API
     * @param  Factory  $cache  holds the lock every process sees
     */
    public function __construct(
        private IntegrationSecrets $secrets,
        private ProviderHosting $hosting,
        private Factory $cache,
    ) {}

    /**
     * Where a provider sends an integration's deliveries.
     *
     * 🛑 Built from `docup.origins.app` and not from the request, for the
     * reason the OIDC callback is: a `Host` header would otherwise choose
     * where another company's server sends a repository's events.
     */
    public static function addressOf(WebhookIntegration $integration): string
    {
        $host = config('docup.origins.app');

        return 'https://'.(is_string($host) ? $host : '').'/_/webhook/'.$integration->uuid;
    }

    /**
     * Install the repository's webhook, or say how to add it by hand.
     *
     * A provider's refusal is an answer here and not an exception: the
     * repository is connected either way, and §8.5.3's polling covers it
     * until the webhook works.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when DocUp acted
     * @param  bool  $newSecret  replace the signing secret, which stops a
     *                           webhook that still has the old one
     *
     * @throws HostingRefused when somebody else is setting up the same webhook
     */
    public function provision(Repository $repository, ?string $actorId = null, bool $newSecret = false): WebhookSetup
    {
        $store = $this->cache->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new \LogicException('the cache store cannot lock, and §8.3.6 needs one that can');
        }

        $lock = $store->lock('webhook:provision:'.$repository->uuid, self::LOCK_SECONDS);

        if ($lock->get() !== true) {
            throw new HostingRefused(HostingRejection::Busy);
        }

        try {
            return $this->provisionLocked($repository, $actorId, $newSecret);
        } finally {
            $lock->release();
        }
    }

    /**
     * The webhook of a repository somebody has just connected: "automatic
     * where the credential permits".
     *
     * @param  string|null  $actorId  raw 16 bytes
     * @return WebhookSetup|null null when there is nothing to try: no
     *                           credential, or a webhook already in place or
     *                           being set up
     */
    public function afterConnecting(Repository $repository, ?string $actorId = null): ?WebhookSetup
    {
        if ($repository->credential_id === null || $repository->webhook_state === 'provisioned') {
            return null;
        }

        try {
            return $this->provision($repository, $actorId);
        } catch (HostingRefused) {
            return null;
        }
    }

    private function provisionLocked(Repository $repository, ?string $actorId, bool $newSecret): WebhookSetup
    {
        $integration = WebhookIntegration::query()->where('repository_id', $repository->id)->first();

        /*
         * 🛑 A new secret, too, when the integration was made for another
         * provider (RM-581): a repository connected as `generic` and later
         * known to be GitHub Enterprise kept DocUp's own signature scheme, the
         * provider signed with its own, and every delivery was refused.
         */
        $made = $newSecret
            || ! $integration instanceof WebhookIntegration
            || $integration->provider !== $repository->provider;

        if ($made) {
            [$integration, $secret] = $this->secrets->provision($repository, actorId: $actorId);
        } else {
            $secret = $this->secrets->open($integration);
        }

        $address = self::addressOf($integration);
        $refusal = null;

        try {
            $this->install($repository, $address, $secret->reveal());
            $state = 'provisioned';
        } catch (HostingRefused $refused) {
            $refusal = $refused->rejection;
            $state = $refusal->needsManualSteps() ? 'manual_required' : 'failed';
        }

        /*
         * §8.22.4 (RM-521): the state and its audit event commit together.
         * The provider's API call above stays outside the transaction, so no
         * row is held while a remote host answers.
         */
        DB::transaction(static function () use ($repository, $state, $actorId, $refusal): void {
            $repository->forceFill(['webhook_state' => $state, 'webhook_checked_at' => now()])->save();

            Audit::record(
                action: 'webhook.setup',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $repository->organisation_id,
                actorId: $actorId,
                subjectType: 'repository',
                subjectId: $repository->id,
                payload: ['state' => $state, 'reason' => $refusal?->value],
            );
        });

        return new WebhookSetup(
            state: $state,
            address: $address,
            events: ProviderHosting::dialectFor($repository->provider)?->events() ?? [],
            refusal: $refusal,
            // 🛑 Only a secret made just now, and only when a person has to
            // paste it. An older one is never shown a second time.
            secret: $made && $state !== 'provisioned' ? $secret : null,
        );
    }

    /** @throws HostingRefused */
    private function install(Repository $repository, string $address, #[\SensitiveParameter] string $secret): void
    {
        $credential = $repository->credential;

        if (! $credential instanceof RepositoryCredential) {
            throw new HostingRefused(HostingRejection::NoApiToken, $repository->provider_host);
        }

        $this->hosting->installHook($credential, RepositoryUrl::parse($repository->clone_url)->path, $address, $secret);
    }
}
