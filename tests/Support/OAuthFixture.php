<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Models\Organisation;
use App\Models\User;
use App\OAuth\AuthorizationCodes;
use App\OAuth\AuthorizationPrompt;
use App\OAuth\AuthorizationRequest;
use App\OAuth\AuthorizingReader;
use App\OAuth\ClientDirectory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.24.10's authorization server with its two seams filled for tests: a
 * client directory of two clients, and a prompt that consents as soon as it
 * is asked.
 *
 * The prompt stands in for RM-361's sign-in and RM-362's consent screen, and
 * nothing else: everything from the validated request onward is the real
 * code. A test that needs a reader to refuse binds its own prompt.
 */
trait OAuthFixture
{
    protected Organisation $organisation;

    protected Organisation $otherOrganisation;

    protected string $verifier;

    protected FakeOAuthClients $clients;

    /** Raw 16 bytes: the organisation binding the fixture's readers sign in through. */
    protected string $bindingId;

    protected const string PUBLIC_CLIENT = FakeOAuthClients::PUBLIC;

    protected const string REDIRECT = 'https://agent.example.test/callback';

    protected const string CONFIDENTIAL_CLIENT = FakeOAuthClients::CONFIDENTIAL;

    protected const string CONFIDENTIAL_SECRET = FakeOAuthClients::CONFIDENTIAL_SECRET;

    protected function setUpOAuth(): void
    {
        config(['docup.mcp.enabled' => true, 'docup.mcp.anonymous' => false, 'docup.origins.app' => null]);
        Cache::flush();

        $this->organisation = Organisation::query()->create(['name' => 'OAuth Co', 'slug' => 'oauth-'.bin2hex(random_bytes(4))]);
        $this->otherOrganisation = Organisation::query()->create(['name' => 'Other Co', 'slug' => 'oauth-o-'.bin2hex(random_bytes(4))]);
        DB::table('organisations')->whereIn('id', [$this->organisation->id, $this->otherOrganisation->id])->update(['agent_access' => 'opt_out']);
        $this->organisation->refresh();
        $this->otherOrganisation->refresh();

        $this->verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

        /*
         * §8.24.8: a grant is refused once the binding its reader signed in
         * through stops being active, so the readers here sign in through a
         * real, active organisation binding.
         */
        $this->bindingId = $this->activeBinding($this->organisation);
        config(['testing.oauth_binding_id' => $this->bindingId, 'testing.oauth_user_id' => null]);

        $this->clients = new FakeOAuthClients;
        $this->app->instance(ClientDirectory::class, $this->clients);

        $this->app->instance(AuthorizationPrompt::class, new class implements AuthorizationPrompt
        {
            public function respond(Request $request, AuthorizationRequest $authorization): Response
            {
                // Read per request: Laravel caches the controller, and with it this prompt.
                $session = config('testing.oauth_session_seconds');
                $user = config('testing.oauth_user_id');

                return new RedirectResponse(app(AuthorizationCodes::class)->issue($authorization, new AuthorizingReader(
                    bindingId: (string) config('testing.oauth_binding_id'),
                    subjectHash: random_bytes(32),
                    userId: is_string($user) ? $user : null,
                    sessionSeconds: is_int($session) ? $session : null,
                )));
            }
        });
    }

    /** An active organisation-scope binding, through the real lifecycle. */
    protected function activeBinding(Organisation $organisation): string
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $bindings = app(Bindings::class);
        $operator = User::factory()->create();

        $id = $bindings->create(
            scopeType: 'organisation',
            scopeId: $organisation->id,
            type: 'reader_token',
            name: 'agents '.bin2hex(random_bytes(2)),
            organisationId: $organisation->id,
        );
        $bindings->transition($id, BindingState::Verifying);
        $bindings->probe($id);
        $bindings->recordTestLogin($id, $operator->id);
        $bindings->transition($id, BindingState::Active);
        $context->forget();

        return $id;
    }

    /** The issuer under the test suite: the request's own origin, since no dashboard origin is configured. */
    protected function issuer(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    protected function resource(?Organisation $organisation = null): string
    {
        return $this->issuer().'/mcp/'.($organisation ?? $this->organisation)->slug;
    }

    protected function challenge(?string $verifier = null): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier ?? $this->verifier, true)), '+/', '-_'), '=');
    }

    /**
     * A valid authorization request, with any parameter overridden or removed (null).
     *
     * @param  array<string, string|null>  $overrides
     * @return TestResponse<Response>
     */
    protected function authorize(array $overrides = []): TestResponse
    {
        $parameters = array_filter(array_merge([
            'response_type' => 'code',
            'client_id' => self::PUBLIC_CLIENT,
            'redirect_uri' => self::REDIRECT,
            'code_challenge' => $this->challenge(),
            'code_challenge_method' => 'S256',
            'resource' => $this->resource(),
            'scope' => 'docs:read',
            'state' => 'xyz',
        ], $overrides), static fn (?string $value): bool => $value !== null);

        return $this->get('/oauth/authorize?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * The query of the redirect an authorization answered with.
     *
     * @param  TestResponse<Response>  $response
     * @return array<string, string>
     */
    protected function redirectQuery(TestResponse $response): array
    {
        $response->assertRedirect();
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    protected function code(): string
    {
        return $this->redirectQuery($this->authorize())['code'];
    }

    /**
     * A form POST to the token or revocation endpoint.
     *
     * @param  array<string, string>  $parameters
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    protected function form(string $uri, array $parameters, array $headers = []): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', $uri, $parameters, [], [], $server, http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * Exchange a code, with any parameter overridden.
     *
     * @param  array<string, string>  $overrides
     * @return TestResponse<Response>
     */
    protected function exchange(string $code, array $overrides = []): TestResponse
    {
        return $this->form('/oauth/token', array_merge([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::REDIRECT,
            'client_id' => self::PUBLIC_CLIENT,
            'code_verifier' => $this->verifier,
            'resource' => $this->resource(),
        ], $overrides));
    }

    /**
     * @return TestResponse<Response>
     */
    protected function refresh(string $refreshToken): TestResponse
    {
        return $this->form('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => self::PUBLIC_CLIENT,
            'resource' => $this->resource(),
        ]);
    }

    /**
     * A full flow's first tokens.
     *
     * @return array{access_token: string, refresh_token: string}
     */
    protected function tokens(): array
    {
        $response = $this->exchange($this->code())->assertOk();

        return ['access_token' => (string) $response->json('access_token'), 'refresh_token' => (string) $response->json('refresh_token')];
    }

    /**
     * An MCP request with a bearer token.
     *
     * @return TestResponse<Response>
     */
    protected function mcp(string $token, ?Organisation $organisation = null): TestResponse
    {
        return $this->call('POST', '/mcp/'.($organisation ?? $this->organisation)->slug, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
            'HTTP_MCP_METHOD' => 'tools/list',
        ], (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']]]));
    }
}
