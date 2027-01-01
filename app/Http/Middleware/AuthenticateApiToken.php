<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Api\RateLimits;
use App\Auth\ApiTokens;
use App\Auth\OrganisationContext;
use App\Models\ApiToken;
use App\Support\LimiterAddress;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a request with a scoped bearer token and declares its tenant
 * (§8.19.2, §8.2.1).
 *
 * 🛑 **The token carries the tenant; the URL does not.** A token is minted for
 * one organisation and that is where its request operates. The alternative —
 * reading an organisation slug from the path and checking the token against it —
 * adds a comparison that can be got wrong, and §8.9.4 is emphatic that no
 * request header or path segment may be trusted to resolve a tenant. Taking it
 * from the credential removes the question.
 *
 * 🛑 **Every rejection is 401 with the same body.** "Expired", "revoked" and
 * "never existed" must be indistinguishable, or somebody sorting through stolen
 * tokens learns which are worth more effort. {@see ApiTokens::find()} already
 * returns null for all three for the same reason; this middleware must not
 * undo that by reporting which.
 */
final class AuthenticateApiToken
{
    /** The request attribute the token is published under. */
    public const ATTRIBUTE = ApiTokens::REQUEST_ATTRIBUTE;

    /**
     * @param  ApiTokens  $tokens  the one minter and verifier of API tokens (§8.13.6)
     * @param  OrganisationContext  $context  declares the organisation the request acts in
     */
    public function __construct(
        private readonly ApiTokens $tokens,
        private readonly OrganisationContext $context,
    ) {}

    /**
     * @param  string  $mode  `required` (the default) or `optional`
     *
     * @throws ThrottleRequestsException when the address has had too many credentials refused this minute
     */
    public function handle(Request $request, \Closure $next, string $mode = 'required'): Response
    {
        $optional = $mode === 'optional';
        $plaintext = $this->bearer($request);

        /*
         * 🛑 §8.19.2's per-address limit, for a caller whose credential is
         * refused. A refusal answers here, before `throttle:api` runs, so
         * no limit counted it: a missing or random bearer cost a token
         * lookup as fast as it could be sent (RM-808, B24-2). Such a caller
         * has no credential, so it is held to the anonymous limit, counted
         * before the lookup it would cost.
         */
        $refusedKey = 'api-refused|'.LimiterAddress::of((string) $request->ip());
        $configured = config('docup.limits.api_refused');
        $allowed = is_numeric($configured) && (int) $configured > 0 ? (int) $configured : RateLimits::ANONYMOUS_PER_MINUTE;

        if (RateLimiter::tooManyAttempts($refusedKey, $allowed)) {
            throw new ThrottleRequestsException(headers: ['Retry-After' => RateLimiter::availableIn($refusedKey)]);
        }

        /*
         * 🛑 `optional` is for ONE endpoint and it is not a convenience.
         *
         * §8.5.22 requires build-log access to be "authorised by the same
         * policy as the project", and a public project may expose its
         * logs to anonymous readers when its owner turns that on — so the
         * log endpoint has to be reachable without a credential in order
         * to then refuse most callers. Everything else keeps the default.
         *
         * 🛑 **A bad token is still 401, even here.** Optional means "no
         * credential is acceptable", never "a wrong credential is
         * ignored": falling through to the anonymous path on a revoked
         * token would silently downgrade a caller who believes they are
         * authenticated, and the public view of a project is not the view
         * they asked for.
         */
        if ($plaintext === null) {
            return $optional ? $next($request) : $this->unauthorised($refusedKey);
        }

        /*
         * 🛑 The address is passed because §8.13.6's CIDR binding is
         * enforced in the resolver, and `find()` has no default for it —
         * a column written at mint and read by nothing is the state an optional
         * parameter brings back.
         *
         * `$request->ip()` is the CLIENT's address only because
         * {@see TrustEdgeProxies} runs first and §8.9.4's trusted-proxy list
         * is configured; with nothing trusted it is the direct peer, which is
         * the safe reading rather than the useful one.
         */
        $token = $this->tokens->find($plaintext, $request->ip());

        if (! $token instanceof ApiToken) {
            return $this->unauthorised($refusedKey);
        }

        /*
         * Declared before `$next`, because route-model binding runs downstream
         * and resolves through the §8.2.1 global scope. Without the context
         * declared first, binding throws rather than filtering — which is the
         * safe direction, and the reason bootstrap/app.php prepends
         * ResolveOrganisation before SubstituteBindings for the web group.
         */
        $this->context->for($token->organisation_id);

        $request->attributes->set(self::ATTRIBUTE, $token);

        /*
         * Recorded before handling, not after. A request that times out or
         * crashes still used the token, and "last used" is read by an operator
         * deciding whether a token is dormant enough to revoke — an undercount
         * there argues for revoking a token that is in use.
         *
         * 🛑 With timestamps off, so `updated_at` still says when the token
         * was last changed. Saved with them on, it moved on every request,
         * which is what this comment said it did not do (RM-808, B22-12).
         * It is still one write per request; `last_used_at` needs it.
         */
        $token->timestamps = false;
        $token->forceFill(['last_used_at' => now()])->saveQuietly();
        $token->timestamps = true;

        return $next($request);
    }

    /**
     * The bearer credential, or null.
     *
     * Only `Authorization: Bearer`, which is what §8.19.2 specifies. A query
     * parameter fallback is not offered on purpose: query strings reach access
     * logs, proxy logs, `Referer` headers and browser history, so a token in
     * one is a token that has been written down in four places nobody audits.
     */
    private function bearer(Request $request): ?string
    {
        $header = $request->header('Authorization');

        if (! is_string($header)) {
            return null;
        }

        if (! str_starts_with($header, 'Bearer ')) {
            return null;
        }

        $value = trim(substr($header, 7));

        return $value === '' ? null : $value;
    }

    /** A 401, counted against the address's refusals. */
    private function unauthorised(string $refusedKey): Response
    {
        RateLimiter::increment($refusedKey, 60);

        return response()->json([
            'error' => 'unauthenticated',
            'message' => 'A valid bearer token is required.',
        ], 401, ['WWW-Authenticate' => 'Bearer']);
    }
}
