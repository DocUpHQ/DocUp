<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\TestLogins\TestLogins;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesBindingRow;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Start §8.12.19's human test login and answer the provider URL to open.
 *
 * 🛑 **The token starts it; a person finishes it.** Whoever holds the token
 * opens the URL in a browser and signs in at the provider; the shared OIDC
 * callback records them as the verifier ({@see OidcTestLogin}). Until then the
 * binding stays in `verifying` and `active` stays refused.
 *
 * For a share-link, reader-token or password binding there is no provider to
 * visit: the body carries a credential issued on the binding (and its
 * password), checked by the driver's own code, and the test login completes
 * in this request. Either way the answer is 201 with `test_login`, whose
 * `completed` says which happened. 422 `binding.test_login_failed`,
 * `binding.test_login_unavailable` (SAML, LDAP, mTLS) or
 * `binding.transition_not_permitted` (not in `verifying`).
 *
 * One action, so one controller (RM-2, RM-26), as the resource
 * verbs leave no name for it ({@see ProjectBindingController} has the rest).
 *
 * RM-372: for a project's binding at `projects/{project}/bindings/…` and for
 * the organisation's own at `organisation/bindings/…`, each found only in the
 * scope its path names ({@see ResolvesBindingRow}).
 */
final class BindingTestLoginController
{
    use ResolvesApiSubjects;
    use ResolvesBindingRow;
    use ResolvesTokenActor;

    /**
     * @param  Bindings  $bindings  the project's authentication bindings
     * @param  TestLogins  $testLogins  the human test login, whatever the method (§8.12.19)
     */
    public function __construct(
        private readonly Bindings $bindings,
        private readonly TestLogins $testLogins,
    ) {}

    /**
     * Test the binding (§8.12.19): one that signs a person in somewhere else answers the address
     * to open, and any other checks what was given.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $row = $this->bindingRow($request);

        $operator = User::query()->whereKey($this->actingToken($request)->user_id)->first();

        if (! $operator instanceof User) {
            abort(401);
        }

        $validated = $request->validate([
            'credential' => ['nullable', 'string', 'max:512'],
            'password' => ['nullable', 'string', 'max:1024'],
            // An allowlist is tested with an address it should let in: this request's own, or the one named.
            'address' => ['nullable', 'ip'],
            'host' => ['nullable', 'string', 'max:253'],
        ]);

        $text = static fn (string $key): ?string => is_string($validated[$key] ?? null) ? $validated[$key] : null;

        $started = $this->testLogins->run(
            bindingId: (string) $row->id,
            operator: $operator,
            presented: ['credential' => $text('credential'), 'password' => $text('password'), 'address' => $text('address') ?? $request->ip()],
            host: $text('host'),
        );

        if ($started === null) {
            return new JsonResponse([
                'data' => Presenter::binding($this->bindingRow($request)),
                'test_login' => ['url' => null, 'expires_at' => null, 'completed' => true],
            ], 201);
        }

        return new JsonResponse([
            'data' => Presenter::binding($this->bindingRow($request)),
            'test_login' => [
                'url' => $started['url'],
                'expires_at' => CarbonImmutable::createFromTimestampUTC($started['expires_at'])->toJSON(),
                'completed' => false,
            ],
        ], 201);
    }
}
