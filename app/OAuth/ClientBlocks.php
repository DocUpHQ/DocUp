<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.24.11: "An installation owner may block a client everywhere, which also
 * ends its grants." By identifier, or by the host an identifier is on, so
 * that a client cannot come back under a second path on the same site.
 */
final readonly class ClientBlocks
{
    /** @param  Grants  $grants  ends what a blocked client already holds */
    public function __construct(private Grants $grants) {}

    /** Whether a client is blocked, by its identifier or its host. */
    public function covers(string $clientId): bool
    {
        $host = ClientIdentifier::host($clientId);

        return DB::table('oauth_client_blocks')
            ->where(static fn ($query) => $query->where('kind', 'client')->where('value_hash', hash('sha256', $clientId, true)))
            ->when($host !== null, static fn ($query) => $query->orWhere(
                static fn ($hosts) => $hosts->where('kind', 'host')->where('value_hash', hash('sha256', (string) $host, true)),
            ))
            ->exists();
    }

    /**
     * Block a client or a host, and revoke every grant it covers.
     *
     * @param  string  $value  a `client_id`, or a host name with no scheme or path
     * @param  string|null  $actorId  raw 16 bytes; null from the operator's shell
     * @return int how many grants were revoked
     *
     * @throws \InvalidArgumentException when the value is neither
     */
    public function block(string $value, ?string $actorId): int
    {
        [$kind, $value] = self::parse($value);

        $added = DB::table('oauth_client_blocks')->insertOrIgnore([
            'id' => Uuid::toBytes(Uuid::v7()),
            'kind' => $kind,
            'value' => $value,
            'created_by' => $actorId,
            'created_at' => now(),
        ]);

        if ($added === 1) {
            self::audit('oauth.client_blocked', $kind, $value, $actorId);
        }

        return $this->grants->revokeForClients(
            static fn (string $client): bool => $kind === 'client' ? $client === $value : ClientIdentifier::host($client) === $value,
            null,
            'client_blocked',
            $actorId,
        );
    }

    /**
     * Lift a block. Grants it ended stay ended: each reader connects again.
     *
     * @param  string  $id  raw 16 bytes
     */
    public function unblock(string $id, ?string $actorId): bool
    {
        $row = DB::table('oauth_client_blocks')->where('id', $id)->first(['kind', 'value']);

        if ($row === null || DB::table('oauth_client_blocks')->where('id', $id)->delete() !== 1) {
            return false;
        }

        self::audit('oauth.client_unblocked', (string) $row->kind, (string) $row->value, $actorId);

        return true;
    }

    /** @return list<array{id: string, kind: string, value: string, created_at: string|null}> newest first */
    public function all(): array
    {
        return array_values(DB::table('oauth_client_blocks')->orderByDesc('created_at')->get()->map(static fn (\stdClass $row): array => [
            'id' => Uuid::toText((string) $row->id),
            'kind' => (string) $row->kind,
            'value' => (string) $row->value,
            'created_at' => is_string($row->created_at) ? $row->created_at : null,
        ])->all());
    }

    /** @return array{string, string} the kind, and the value as it is compared */
    private static function parse(string $value): array
    {
        $value = trim($value);

        if (ClientIdentifier::isMetadataUrl($value) || str_starts_with($value, RegisteredClients::PREFIX)) {
            return ['client', $value];
        }

        $host = strtolower(rtrim($value, '.'));

        if (strlen($host) <= 253 && preg_match('/^(?=.*[a-z])[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host) === 1) {
            return ['host', $host];
        }

        throw new \InvalidArgumentException('Give a client\'s identifier URL, or a host name such as agent.example.com.');
    }

    private static function audit(string $action, string $kind, string $value, ?string $actorId): void
    {
        Audit::record(
            action: $action,
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            actorId: $actorId,
            subjectType: 'oauth_client',
            reasonCode: $actorId === null ? 'changed_by_operator' : 'changed_by_owner',
            payload: ['kind' => $kind, 'value' => $value],
        );
    }
}
