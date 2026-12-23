<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Organisation;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.24.11's client policy: which clients an organisation's readers may
 * connect, and its administrators' decision about each.
 *
 * 🛑 Read on every request an agent makes ({@see Clients::isAllowed()}), so a
 * refusal, a withdrawn approval or a stricter policy stops a client at its
 * next request, with nothing cached to expire (§10.8's `agent_grant` row).
 */
final readonly class ClientApprovals
{
    /** §8.24.11: `approved` is the default. */
    public const array POLICIES = ['approved', 'any'];

    /**
     * The most requests that wait at once. Any signed-in reader can cause
     * one, and each tells the administrators, so an endless supply of client
     * URLs must not become an endless supply of mail.
     */
    public const int MAX_PENDING = 25;

    /**
     * @param  Grants  $grants  ends a refused client's grants
     * @param  Notifications  $notifications  tells the administrators (§8.18)
     */
    public function __construct(private Grants $grants, private Notifications $notifications) {}

    /** The organisation's client policy. */
    public static function policy(Organisation $organisation): string
    {
        $value = $organisation->getAttribute('agent_client_policy');

        return is_string($value) && in_array($value, self::POLICIES, true) ? $value : 'approved';
    }

    /**
     * Set the client policy and the grant lifetime, audited.
     *
     * @param  int  $grantDays  §8.24.10: 1 to 90
     *
     * @throws \InvalidArgumentException when either is out of range
     */
    public function configure(Organisation $organisation, string $policy, int $grantDays, ?string $actorId): void
    {
        if (! in_array($policy, self::POLICIES, true)) {
            throw new \InvalidArgumentException('The client policy is approved or any.');
        }

        if ($grantDays < 1 || $grantDays > Grants::GRANT_DAYS_MAX) {
            throw new \InvalidArgumentException('A connection lasts 1 to '.Grants::GRANT_DAYS_MAX.' days.');
        }

        $before = ['policy' => self::policy($organisation), 'grant_days' => Grants::days($organisation)];

        DB::transaction(function () use ($organisation, $policy, $grantDays, $before, $actorId): void {
            DB::table('organisations')->where('id', $organisation->id)->update(['agent_client_policy' => $policy, 'agent_grant_days' => $grantDays]);
            self::audit('organisation.agent_client_policy_updated', $organisation, $organisation->id, 'organisation', $actorId, [
                'before' => $before['policy'], 'after' => $policy, 'grant_days_before' => $before['grant_days'], 'grant_days_after' => $grantDays,
            ]);
        });

        $organisation->setAttribute('agent_client_policy', $policy);
        $organisation->setAttribute('agent_grant_days', $grantDays);
    }

    /** The administrators' decision about a client: pending, approved, refused, or null when nobody has asked. */
    public function state(string $clientId, Organisation $organisation): ?string
    {
        $state = DB::table('oauth_client_approvals')->where('organisation_id', $organisation->id)->where('client_hash', hash('sha256', $clientId, true))->value('state');

        return is_string($state) ? $state : null;
    }

    /** Whether the policy and the decision together let readers connect a metadata-document client. */
    public function admits(string $clientId, Organisation $organisation): bool
    {
        $state = $this->state($clientId, $organisation);

        return $state === 'approved' || ($state !== 'refused' && self::policy($organisation) === 'any');
    }

    /**
     * Ask the administrators about a client, once: a second reader asking
     * for the same client finds the request already waiting.
     *
     * 🛑 The reader is not recorded. Which person tried which AI application
     * is not the organisation's to know from a request that was never granted.
     */
    public function request(Organisation $organisation, OAuthClient $client): void
    {
        if (DB::table('oauth_client_approvals')->where('organisation_id', $organisation->id)->where('state', 'pending')->count() >= self::MAX_PENDING) {
            return;
        }

        $id = Uuid::toBytes(Uuid::v7());
        $added = DB::table('oauth_client_approvals')->insertOrIgnore([
            'id' => $id,
            'organisation_id' => $organisation->id,
            'client' => $client->id,
            'name' => $client->name,
            'state' => 'pending',
            'requested_at' => now(),
        ]);

        if ($added !== 1) {
            return;
        }

        self::audit('oauth.client_approval_requested', $organisation, $id, 'oauth_client_approval', null, ['client' => $client->id, 'name' => $client->name]);
        /*
         * 🛑 The host and not the name. The application wrote its own name,
         * and this goes to mail and to chat rooms, which render links and
         * mentions. The page shows both, side by side.
         */
        $this->notifications->dispatch(
            event: NotificationEvent::AgentClientRequested,
            organisationId: $organisation->id,
            data: ['host' => (string) ClientIdentifier::host($client->id)],
        );
    }

    /**
     * Approve or refuse a client. Refusing one that was approved ends its
     * grants in this organisation.
     *
     * @param  string  $id  raw 16 bytes, the approval
     * @param  bool  $approve  true to approve
     */
    public function decide(Organisation $organisation, string $id, bool $approve, ?string $actorId): bool
    {
        $row = DB::table('oauth_client_approvals')->where('id', $id)->where('organisation_id', $organisation->id)->first(['client', 'state']);

        if ($row === null) {
            return false;
        }

        $state = $approve ? 'approved' : 'refused';
        $client = (string) $row->client;

        if ($row->state === $state) {
            return true;
        }

        DB::transaction(function () use ($organisation, $id, $state, $actorId, $client, $row): void {
            DB::table('oauth_client_approvals')->where('id', $id)->update(['state' => $state, 'decided_by' => $actorId, 'decided_at' => now()]);
            self::audit('oauth.client_'.$state, $organisation, $id, 'oauth_client_approval', $actorId, ['client' => $client, 'before' => (string) $row->state]);

            if ($state === 'refused') {
                $this->grants->revokeForClients(static fn (string $held): bool => $held === $client, $organisation->id, 'client_refused', $actorId);
            }
        });

        return true;
    }

    /** @return list<array{id: string, client_id: string, host: string|null, name: string, state: string, requested_at: string, decided_at: string|null}> waiting first, then newest */
    public function all(Organisation $organisation): array
    {
        return array_values(DB::table('oauth_client_approvals')->where('organisation_id', $organisation->id)
            ->orderByRaw("state = 'pending' DESC")->orderByDesc('requested_at')->limit(200)->get()
            ->map(static fn (\stdClass $row): array => [
                'id' => Uuid::toText((string) $row->id),
                'client_id' => (string) $row->client,
                'host' => ClientIdentifier::host((string) $row->client),
                'name' => (string) $row->name,
                'state' => (string) $row->state,
                'requested_at' => (string) $row->requested_at,
                'decided_at' => is_string($row->decided_at) ? $row->decided_at : null,
            ])->all());
    }

    /** @param  array<string, string|int>  $payload */
    private static function audit(string $action, Organisation $organisation, string $subjectId, string $subjectType, ?string $actorId, array $payload): void
    {
        Audit::record(
            action: $action,
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $organisation->id,
            actorId: $actorId,
            subjectType: $subjectType,
            subjectId: $subjectId,
            reasonCode: match ($action) {
                'oauth.client_approval_requested' => 'asked_by_reader',
                default => $actorId === null ? 'changed_by_operator' : 'changed_by_administrator',
            },
            payload: $payload,
        );
    }
}
