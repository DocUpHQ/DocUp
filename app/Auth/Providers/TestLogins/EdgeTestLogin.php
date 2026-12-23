<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\TestLogins;

use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\BindingRejection;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\DriverRegistry;
use App\Auth\Providers\ReaderPresentation;
use App\Models\User;
use App\Support\SecretToken;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.12.19's human test login, for a method that signs a reader in by what
 * arrives with the request (RM-437): a client certificate, a header a trusted
 * proxy adds, or a driver from a package.
 *
 * 🛑 It has to be a real request to a documentation address. Whether the
 * certificate or the header arrives is decided by the TLS terminator in front of
 * DocUp, for that hostname, so a check made from the dashboard or a terminal
 * would prove something about another address. The operator opens a link on one,
 * with their own certificate or through their own proxy, and the driver decides
 * that request exactly as it would a reader's.
 */
final readonly class EdgeTestLogin
{
    /** On every documentation host. The path is reserved (§7.3). */
    public const string PATH = '/_/auth/test-login';

    /**
     * @param  Bindings  $bindings  the binding under test, and where its verification is recorded
     * @param  PendingTestLogins  $pending  the single-use link and who asked for it
     */
    public function __construct(private Bindings $bindings, private PendingTestLogins $pending) {}

    /**
     * Start a test login, and answer the documentation address the operator opens.
     *
     * @param  string  $bindingId  raw 16 bytes
     * @param  string|null  $host  the documentation host to test on; the first one that is live when null
     * @return array{url: string, expires_at: int}
     *
     * @throws BindingRefused when the binding is not in `verifying`, or no live documentation host matches
     */
    public function begin(string $bindingId, User $operator, ?string $host = null): array
    {
        $binding = $this->bindings->byId($bindingId);

        if ($binding === null) {
            throw BindingRefused::of(BindingRejection::UnknownDriver, 'no such binding');
        }

        PendingTestLogins::assertWaiting($binding);

        $live = DB::table('domains')
            ->join('domain_mounts', 'domain_mounts.domain_id', '=', 'domains.id')
            ->where('domains.state', 'active')
            ->when($host !== null, static fn ($query) => $query->where('domains.host', strtolower((string) $host)))
            ->when($binding->organisationId !== null, static fn ($query) => $query->where('domains.organisation_id', $binding->organisationId))
            ->when($binding->projectId !== null, static fn ($query) => $query->where('domain_mounts.project_id', $binding->projectId))
            ->orderBy('domains.id')
            ->value('domains.host');

        if (! is_string($live)) {
            throw BindingRefused::of(
                BindingRejection::TestLoginUnavailable,
                'this method is tested on a documentation address, and '.($host === null ? 'none is live yet' : $host.' is not a live one'),
            );
        }

        $token = SecretToken::generate('docup_test_login');

        return [
            'url' => 'https://'.$live.self::PATH.'?'.http_build_query(['token' => $token]),
            'expires_at' => $this->pending->open($binding, $operator, $token, [], null),
        ];
    }

    /**
     * Decide the operator's own request, and record the verification when it is
     * one the binding admits.
     *
     * A refusal spends nothing, so the operator can correct their certificate or
     * their proxy and load the page again.
     *
     * @param  ReaderPresentation  $presented  what the operator's own request carried
     * @return bool|null true when it passed, false when the binding does not admit
     *                   this request, null when the token names no waiting test login
     */
    public function complete(string $token, ReaderPresentation $presented): ?bool
    {
        $row = $this->pending->find($token);
        $binding = $row === null || $row->consumed_at !== null || strtotime((string) $row->expires_at.' UTC') <= time()
            ? null
            : $this->bindings->byId((string) $row->binding_id);
        $driver = $binding === null ? null : DriverRegistry::for($binding->type);

        if ($row === null || $binding === null || $driver === null || $row->nonce_hash !== null || $row->in_response_to !== null) {
            return null;
        }

        PendingTestLogins::assertWaiting($binding);

        $satisfied = $driver->attempt($binding, $presented)->satisfied;

        if (! $satisfied) {
            return false;
        }

        if (! $this->pending->claim((string) $row->id)) {
            return null;
        }

        $this->bindings->recordTestLogin($binding->id, (string) $row->operator_id);

        return true;
    }
}
