<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\CredentialTestLogin;
use App\Auth\Providers\Oidc\OidcTestLogin;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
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
 * Phase 42 (RM-2, RM-26): one action, so one controller, as the resource
 * verbs leave no name for it ({@see ProjectBindingController} has the rest).
 */
final class BindingTestLoginController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * @param  Bindings  $bindings  the project's authentication bindings
     * @param  OidcTestLogin  $testLogins  the human test login for an OIDC binding (§8.12.19)
     * @param  CredentialTestLogin  $credentialTests  the human test login for a credential binding
     *                                                (§8.12.19)
     */
    public function __construct(
        private readonly Bindings $bindings,
        private readonly OidcTestLogin $testLogins,
        private readonly CredentialTestLogin $credentialTests,
    ) {}

    /**
     * Test the binding: an OIDC binding answers the provider URL a person opens to finish the
     * login, and any other kind checks the credential or password given (§8.12.19).
     */
    public function __invoke(Request $request, string $project, string $binding): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        $row = $this->found($resolved, $binding);

        $operator = User::query()->whereKey($this->actingToken($request)->user_id)->first();

        if (! $operator instanceof User) {
            abort(401);
        }

        if ($row->type !== 'oidc') {
            /*
             * A credential driver's test login completes here: the person
             * presents a credential issued on the binding, and the driver's
             * own checks decide (§8.12.19; CredentialTestLogin).
             */
            $validated = $request->validate([
                'credential' => ['nullable', 'string', 'max:512'],
                'password' => ['nullable', 'string', 'max:1024'],
            ]);

            $this->credentialTests->attempt(
                bindingId: (string) $row->id,
                operator: $operator,
                credential: is_string($validated['credential'] ?? null) ? $validated['credential'] : null,
                password: is_string($validated['password'] ?? null) ? $validated['password'] : null,
                address: $request->ip(),
            );

            return new JsonResponse([
                'data' => Presenter::binding($this->found($resolved, $binding)),
                'test_login' => ['url' => null, 'expires_at' => null, 'completed' => true],
            ], 201);
        }

        $started = $this->testLogins->begin((string) $row->id, $operator);

        return new JsonResponse([
            'data' => Presenter::binding($this->found($resolved, $binding)),
            'test_login' => [
                'url' => $started['url'],
                'expires_at' => CarbonImmutable::createFromTimestampUTC($started['expires_at'])->toJSON(),
                'completed' => false,
            ],
        ], 201);
    }

    private function found(Project $project, string $binding): \stdClass
    {
        return $this->bindings->rowForProject($project, $binding) ?? throw $this->notFound();
    }
}
