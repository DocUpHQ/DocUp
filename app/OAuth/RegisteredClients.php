<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Organisation;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.24.11's pre-registered clients: created by an organisation's
 * administrator, for a client that has no metadata document. Known to that
 * organisation only, and approved by being created.
 *
 * 🛑 There is no registration endpoint (§18.31). These are written by an
 * administrator, through the dashboard, the API or the CLI, and by nobody else.
 */
final readonly class RegisteredClients
{
    public const string PREFIX = 'docup_app_';

    /** The most one organisation may register, so the list stays one a person can read. */
    public const int MAX_PER_ORGANISATION = 100;

    /** @param  Grants  $grants  ends a removed client's grants */
    public function __construct(private Grants $grants) {}

    /**
     * Register a client.
     *
     * @param  list<string>  $redirectUris  each `https`, or `http` on a loopback host
     * @param  bool  $confidential  whether it authenticates with a secret
     * @param  string|null  $actorId  raw 16 bytes
     * @return array{client: OAuthClient, id: string, secret: string|null} 🛑 the secret, once and never again
     *
     * @throws \InvalidArgumentException when a redirect or the name is refused
     */
    public function create(Organisation $organisation, string $name, array $redirectUris, bool $confidential, ?string $actorId): array
    {
        $redirects = MetadataDocuments::redirects($redirectUris);
        $name = MetadataDocuments::name($name, '');

        if ($name === '') {
            throw new \InvalidArgumentException('Give the application a name.');
        }

        if ($redirects === null) {
            throw new \InvalidArgumentException('Each redirect must be an https address, or http on 127.0.0.1, [::1] or localhost, with no fragment.');
        }

        if (DB::table('oauth_clients')->where('organisation_id', $organisation->id)->count() >= self::MAX_PER_ORGANISATION) {
            throw new \InvalidArgumentException('An organisation can register '.self::MAX_PER_ORGANISATION.' applications. Remove one first.');
        }

        $id = Uuid::toBytes(Uuid::v7());
        $clientId = self::PREFIX.bin2hex(random_bytes(16));
        $secret = $confidential ? SecretToken::generate('docup_ocs') : null;

        DB::transaction(function () use ($organisation, $name, $redirects, $id, $clientId, $secret, $actorId): void {
            DB::table('oauth_clients')->insert([
                'id' => $id,
                'kind' => 'registered',
                'organisation_id' => $organisation->id,
                'client' => $clientId,
                'name' => $name,
                'redirect_uris' => json_encode($redirects, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'secret_hash' => $secret === null ? null : SecretToken::hash($secret),
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            self::audit('oauth.client_registered', $organisation, $id, $actorId, ['client' => $clientId, 'name' => $name, 'confidential' => $secret !== null]);
        });

        return ['client' => new OAuthClient($clientId, $name, $redirects, $secret === null ? null : SecretToken::hash($secret)), 'id' => Uuid::toText($id), 'secret' => $secret];
    }

    /**
     * Remove a client and end its grants.
     *
     * @param  string  $id  raw 16 bytes
     */
    public function delete(Organisation $organisation, string $id, ?string $actorId): bool
    {
        $row = DB::table('oauth_clients')->where('id', $id)->where('organisation_id', $organisation->id)->where('kind', 'registered')->first(['client', 'name']);

        if ($row === null) {
            return false;
        }

        $client = (string) $row->client;

        DB::transaction(function () use ($organisation, $id, $actorId, $client, $row): void {
            DB::table('oauth_clients')->where('id', $id)->delete();
            $this->grants->revokeForClients(static fn (string $held): bool => $held === $client, $organisation->id, 'client_removed', $actorId);
            self::audit('oauth.client_removed', $organisation, $id, $actorId, ['client' => $client, 'name' => (string) $row->name]);
        });

        return true;
    }

    /** A registered client of this organisation, or null. */
    public function find(string $clientId, Organisation $organisation): ?OAuthClient
    {
        $row = DB::table('oauth_clients')
            ->where('client_hash', hash('sha256', $clientId, true))
            ->where('kind', 'registered')
            ->where('organisation_id', $organisation->id)
            ->first();

        return $row === null ? null : MetadataDocuments::client($row);
    }

    /** @return list<array{id: string, client_id: string, name: string, redirect_uris: list<string>, confidential: bool, created_at: string|null}> by name */
    public function all(Organisation $organisation): array
    {
        return array_values(DB::table('oauth_clients')->where('organisation_id', $organisation->id)->where('kind', 'registered')->orderBy('name')->get()
            ->map(static function (\stdClass $row): array {
                $client = MetadataDocuments::client($row);

                return [
                    'id' => Uuid::toText((string) $row->id),
                    'client_id' => $client->id,
                    'name' => $client->name,
                    'redirect_uris' => $client->redirectUris,
                    'confidential' => $client->isConfidential(),
                    'created_at' => is_string($row->created_at) ? $row->created_at : null,
                ];
            })->all());
    }

    /** @param  array<string, string|bool>  $payload */
    private static function audit(string $action, Organisation $organisation, string $id, ?string $actorId, array $payload): void
    {
        Audit::record(
            action: $action,
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $organisation->id,
            actorId: $actorId,
            subjectType: 'oauth_client',
            subjectId: $id,
            reasonCode: $actorId === null ? 'changed_by_operator' : 'changed_by_administrator',
            payload: $payload,
        );
    }
}
