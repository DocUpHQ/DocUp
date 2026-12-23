<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Auth\Providers\Bindings;
use App\Models\Organisation;
use App\Support\Uuid;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * §8.24.13's connected agents: a person's own, and an organisation's.
 *
 * 🛑 Each list and each revocation starts from whose it is. A grant outside
 * the caller's own set is not found, whatever its identifier.
 */
final readonly class ConnectedAgents
{
    /** The most rows a list answers with, newest first. */
    public const int LIMIT = 200;

    /**
     * @param  Grants  $grants  ends one
     * @param  Bindings  $bindings  names the binding a reader signed in through (§8.12.2: its one reader)
     */
    public function __construct(private Grants $grants, private Bindings $bindings) {}

    /**
     * What this person's agents can reach, in every organisation.
     *
     * @param  string  $userId  raw 16 bytes
     * @return list<array{id: string, client: string, host: string|null, organisation: string, granted_at: string, last_used_at: string|null, expires_at: string}>
     */
    public function ofUser(string $userId): array
    {
        return array_values(self::live()->where('oauth_grants.user_id', $userId)->get()->map(
            static fn (\stdClass $row): array => self::row($row) + ['organisation' => (string) $row->organisation_name],
        )->all());
    }

    /**
     * Every agent connected to an organisation, and the reader it acts for:
     * by name where one is known, and otherwise by the start of the
     * subject's hash, which tells two readers apart and names neither.
     *
     * @return list<array{id: string, client: string, host: string|null, reader: string, binding: string|null, agreed_by: string, granted_at: string, last_used_at: string|null, expires_at: string}>
     */
    public function ofOrganisation(Organisation $organisation): array
    {
        $rows = self::live()->where('oauth_grants.organisation_id', $organisation->id)->get();
        $names = $this->bindings->namesOf(array_values(array_unique(array_filter($rows->pluck('binding_id')->all(), is_string(...)))));

        return array_values($rows->map(
            static fn (\stdClass $row): array => self::row($row) + [
                'reader' => match (true) {
                    is_string($row->user_name) => $row->user_name,
                    is_string($row->display_label) && $row->display_label !== '' => $row->display_label,
                    default => bin2hex(substr((string) $row->subject_hash, 0, 4)),
                },
                'binding' => is_string($row->binding_id) ? ($names[$row->binding_id] ?? null) : null,
                // §8.24.12: a provider's can come back without anybody being asked.
                'agreed_by' => (string) $row->agreed_by,
            ],
        )->all());
    }

    /**
     * End one of this person's connections.
     *
     * @param  string  $userId  raw 16 bytes
     * @param  string  $grantId  raw 16 bytes
     */
    public function revokeOwn(string $userId, string $grantId): bool
    {
        // `first()`, not `value()`, which answers with the first column already selected: the grant's own id.
        $grant = self::live()->where('oauth_grants.user_id', $userId)->where('oauth_grants.id', $grantId)->first();

        return $grant !== null && $this->grants->revoke($grantId, (string) $grant->organisation_id, 'revoked_by_reader', $userId);
    }

    /**
     * End one of an organisation's connections.
     *
     * @param  string  $grantId  raw 16 bytes
     * @param  string|null  $actorId  raw 16 bytes
     */
    public function revokeIn(Organisation $organisation, string $grantId, ?string $actorId): bool
    {
        return self::live()->where('oauth_grants.organisation_id', $organisation->id)->where('oauth_grants.id', $grantId)->exists()
            && $this->grants->revoke($grantId, $organisation->id, 'revoked_by_administrator', $actorId);
    }

    /** Grants that can still be used, with what a list shows of each. */
    private static function live(): Builder
    {
        return DB::table('oauth_grants')
            ->join('organisations', 'organisations.id', '=', 'oauth_grants.organisation_id')
            ->leftJoin('oauth_clients', 'oauth_clients.client_hash', '=', 'oauth_grants.client_hash')
            ->leftJoin('users', 'users.id', '=', 'oauth_grants.user_id')
            ->leftJoin('reader_identities', 'reader_identities.id', '=', 'oauth_grants.reader_identity_id')
            ->whereNull('oauth_grants.revoked_at')
            ->where('oauth_grants.expires_at', '>', now())
            ->orderByDesc('oauth_grants.created_at')
            ->limit(self::LIMIT)
            ->select([
                'oauth_grants.id', 'oauth_grants.organisation_id', 'oauth_grants.client', 'oauth_grants.subject_hash', 'oauth_grants.created_at',
                'oauth_grants.last_used_at', 'oauth_grants.expires_at', 'organisations.name as organisation_name',
                'oauth_clients.name as client_name', 'users.name as user_name', 'reader_identities.display_label',
                'oauth_grants.binding_id', 'oauth_grants.agreed_by',
            ]);
    }

    /** @return array{id: string, client: string, host: string|null, granted_at: string, last_used_at: string|null, expires_at: string} */
    private static function row(\stdClass $row): array
    {
        return [
            'id' => Uuid::toText((string) $row->id),
            'client' => is_string($row->client_name) ? $row->client_name : (string) $row->client,
            'host' => ClientIdentifier::host((string) $row->client),
            'granted_at' => (string) $row->created_at,
            'last_used_at' => is_string($row->last_used_at) ? $row->last_used_at : null,
            'expires_at' => (string) $row->expires_at,
        ];
    }
}
