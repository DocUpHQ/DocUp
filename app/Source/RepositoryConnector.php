<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Component;
use App\Models\ComponentSource;
use App\Models\Repository;
use App\Models\RepositoryCredential;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.3.2: "A repository MUST be connectable once and attachable to many
 * components and projects."
 *
 * 🛑 "Connectable once" is a property of the *data*, not of the UI. The second
 * attempt to connect the same repository must return the **same row**, so that
 * two projects attaching the same monorepo share one credential, one webhook
 * and one fetch — rather than two rows that both provision a webhook and each
 * clone the same bytes. {@see connect()} is therefore an upsert keyed on
 * {@see Repository::locate()}, not an insert.
 *
 * 🛑 Resolution is by **stable identifier first**. A repository renamed at the
 * provider arrives with a new URL and the same identifier; resolving by URL
 * would miss it, insert a duplicate, and leave every existing component
 * pointing at a repository nobody fetches any more. ADR 0009 verified that
 * every provider in §8.3.1 supplies such an identifier, which is what makes
 * this order available.
 */
final readonly class RepositoryConnector
{
    /** @param  GitUrlPolicy  $policy  §8.3.4's repository URL rules */
    public function __construct(private GitUrlPolicy $policy) {}

    /**
     * Connect a repository, or return the one already connected.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string  $url  an `https` or ssh address. An ssh one is stored,
     *                       shown and read as its HTTPS form
     * @param  string|null  $providerRepoId  the provider's own identifier, in
     *                                       whatever spelling it supplied;
     *                                       canonicalised here
     * @param  RepositoryCredential|null  $credential  one stored for the same
     *                                                 host as the URL's
     * @param  string|null  $actorId  who connected it, as raw 16 bytes
     *
     * @throws SourceRefused when §8.3.4 refuses the URL, or the credential is
     *                       another host's
     */
    public function connect(
        string $organisationId,
        string $url,
        ?Provider $provider = null,
        ?string $providerRepoId = null,
        ?RepositoryCredential $credential = null,
        bool $submodulesEnabled = false,
        bool $enforceAddressPolicy = true,
        ?string $actorId = null,
    ): Repository {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($organisationId, $url, $provider, $providerRepoId, $credential, $submodulesEnabled, $enforceAddressPolicy, $actorId): Repository {
            $address = RepositoryUrl::parse($url);

            /*
             * 🛑 DocUp has no ssh transport: a plan reads the branches over HTTPS,
             * and the fetch's only way out is an HTTPS proxy. An ssh address was
             * once stored as it was typed, and nothing could ever build it
             * (RM-287). Changed before the address is checked, so that the
             * address DocUp checks is the address git is given.
             */
            if ($address->scheme === 'ssh') {
                $url = $address->httpsAddress($provider ?? $credential?->provider);
            }

            $inspected = $this->policy->inspect($url, $enforceAddressPolicy);

            /*
             * 🛑 Before anything is stored. git sends the credential to whatever
             * host the clone URL names, so this comparison is what keeps a
             * github.com token away from a server somebody else runs.
             */
            if ($credential instanceof RepositoryCredential && $credential->provider_host !== $inspected->url->host) {
                throw new SourceRefused(SourceRejection::CredentialForAnotherHost, $inspected->url->host);
            }

            // A self-hosted server's name says nothing about what runs on it, and
            // whoever stored a credential for it did.
            $provider ??= $credential instanceof RepositoryCredential ? $credential->provider : $inspected->provider;

            /*
             * 🛑 Canonicalise before storing or comparing. `{A1B2…}` and `a1b2…`
             * are one Bitbucket repository, `042` and `42` are one GitHub
             * repository, and a column that stores whichever spelling arrived has
             * a uniqueness constraint that does not constrain (ADR 0009). A value
             * that does not fit the provider's shape becomes null and the §8.3.8
             * URL fallback carries the row, because storing an uninterpretable
             * identifier is worse than storing none.
             */
            $canonicalId = $providerRepoId === null ? null : $provider->canonicaliseIdentifier($providerRepoId);

            $existing = Repository::locate(
                $provider,
                $inspected->url->host,
                $canonicalId,
                $inspected->url->normalised,
            );

            if ($existing instanceof Repository) {
                return $this->reconcile($existing, $inspected, $canonicalId, $credential, $provider, $actorId);
            }

            /*
             * 🛑 A disconnected repository is only soft-deleted and still holds
             * its unique keys (RM-582, §8.3.2). Connecting it again inserted a
             * second row and answered 500 for the thirty days until the purge;
             * it is brought back instead, and its webhook set up again.
             */
            $disconnected = Repository::onlyTrashed()
                ->where('normalised_url', $inspected->url->normalised)
                ->first();

            if ($disconnected instanceof Repository) {
                $disconnected->forceFill(['deleted_at' => null, 'webhook_state' => 'unprovisioned'])->save();

                Audit::record(
                    action: 'repository.connected',
                    actorType: ActorType::User,
                    organisationId: $organisationId,
                    actorId: $actorId,
                    subjectType: 'repository',
                    subjectId: $disconnected->id,
                    payload: ['provider' => $disconnected->provider->value, 'restored' => true],
                );

                return $this->reconcile($disconnected, $inspected, $canonicalId, $credential, $provider, $actorId);
            }

            $repository = new Repository;
            $repository->organisation_id = $organisationId;
            $repository->provider = $provider;
            $repository->provider_host = $inspected->url->host;
            $repository->provider_repo_id = $canonicalId;
            $repository->normalised_url = $inspected->url->normalised;
            $repository->clone_url = $inspected->url->canonical;
            $repository->submodules_enabled = $submodulesEnabled;
            $repository->credential_id = $credential?->id;
            $repository->save();

            Audit::record(
                action: 'repository.connected',
                actorType: ActorType::User,
                organisationId: $organisationId,
                actorId: $actorId,
                subjectType: 'repository',
                subjectId: $repository->id,
                payload: [
                    'provider' => $provider->value,
                    'has_stable_identifier' => $canonicalId !== null,
                    'submodules_enabled' => $submodulesEnabled,
                ],
            );

            return $repository;
        });
    }

    /**
     * Attach a connected repository to a component.
     *
     * The second half of §8.3.2. One repository, many sources: a monorepo
     * contributing three components holds three of these rows at three paths,
     * and each component mounts into whichever projects want it.
     */
    public function attach(Repository $repository, Component $component, string $sourcePath = ''): ComponentSource
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($repository, $component, $sourcePath): ComponentSource {
            $source = new ComponentSource;
            $source->organisation_id = $repository->organisation_id;
            $source->component_id = $component->id;
            $source->repository_id = $repository->id;
            $source->source_path = trim($sourcePath, '/');
            $source->save();

            Audit::record(
                action: 'repository.attached',
                actorType: ActorType::User,
                organisationId: $repository->organisation_id,
                subjectType: 'component_source',
                subjectId: $source->id,
                payload: ['repository_id' => bin2hex($repository->id)],
            );

            return $source;
        });
    }

    /**
     * Bring an existing row up to date with what the provider now says.
     *
     * 🛑 This is where a **rename survives**. The row was found by its stable
     * identifier; its URL no longer matches, so the URL is corrected and the
     * attachment is untouched. The inverse — refusing to update, or creating a
     * second row — is what §8.3.8 exists to prevent: "so a repository rename
     * or transfer does not orphan components".
     *
     * An identifier is also **learned** here: a repository attached before we
     * could recognise its provider carries none, and the first connect that
     * supplies one records it rather than creating a second row.
     */
    private function reconcile(
        Repository $repository,
        InspectedRepositoryUrl $inspected,
        ?string $canonicalId,
        ?RepositoryCredential $credential,
        Provider $provider,
        ?string $actorId = null,
    ): Repository {
        $changes = [];
        $credentialBefore = $repository->credential_id;
        $urlBefore = $repository->normalised_url;

        /*
         * 🛑 A `generic` repository learns what it is (RM-581, §8.3.6). A
         * self-hosted server connected with no account was stored as generic;
         * connected again with one, as the guide says, it stayed generic, so
         * its webhook expected DocUp's signature, the provider sent its own,
         * every push was refused, and polling skipped it because the hook was
         * "set up". Only generic is replaced: a known provider is never
         * changed by a later connection.
         */
        if ($repository->provider === Provider::Generic && $provider !== Provider::Generic) {
            $repository->provider = $provider;
            $repository->webhook_state = 'unprovisioned';
            $changes[] = 'provider';
        }

        if ($canonicalId !== null && $repository->provider_repo_id !== $canonicalId) {
            if ($repository->provider_repo_id === null) {
                $repository->provider_repo_id = $canonicalId;
                $changes[] = 'provider_repo_id';
            } else {
                /*
                 * The URL matched but the identifier did not. That is not a
                 * rename — it is a **different repository at a reused URL**,
                 * which happens when one is deleted and another created with
                 * the same name. Linking them would hand the new repository's
                 * builds to the old one's components.
                 */
                throw new SourceRefused(
                    SourceRejection::AddressReused,
                    $inspected->url->host,
                    ['reason' => 'url_reused_by_a_different_repository'],
                );
            }
        }

        if ($repository->normalised_url !== $inspected->url->normalised) {
            $repository->normalised_url = $inspected->url->normalised;
            $repository->clone_url = $inspected->url->canonical;
            $changes[] = 'normalised_url';
        } elseif (str_starts_with($repository->clone_url, 'ssh://')) {
            // Connected while ssh addresses were stored as typed (RM-287).
            $repository->clone_url = $inspected->url->canonical;
            $changes[] = 'clone_url';
        }

        if ($credential !== null && $repository->credential_id !== $credential->id) {
            $repository->credential_id = $credential->id;
            $changes[] = 'credential_id';
        }

        if ($changes === []) {
            return $repository;
        }

        $repository->save();

        /*
         * 🛑 By whoever connected it again, with what changed. A person always
         * asks for this, and repointing a repository at another address or
         * another account was recorded as the system's act, naming nobody
         * (RM-793, B15-6).
         */
        Audit::record(
            action: 'repository.reconciled',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $repository->organisation_id,
            actorId: $actorId,
            subjectType: 'repository',
            subjectId: $repository->id,
            payload: ['changed' => $changes] + array_filter([
                'credential_from' => in_array('credential_id', $changes, true) && is_string($credentialBefore) ? Uuid::toText($credentialBefore) : null,
                'credential_to' => in_array('credential_id', $changes, true) && is_string($repository->credential_id) ? Uuid::toText($repository->credential_id) : null,
                'url_from' => in_array('normalised_url', $changes, true) ? $urlBefore : null,
                'url_to' => in_array('normalised_url', $changes, true) ? $repository->normalised_url : null,
            ], static fn (?string $value): bool => $value !== null),
        );

        return $repository;
    }
}
