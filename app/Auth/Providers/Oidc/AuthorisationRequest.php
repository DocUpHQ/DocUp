<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\Oidc;

use App\Auth\Providers\BindingContext;
use App\Support\LocalPath;
use App\Support\Uuid;

/**
 * 🛑 The authorisation URL, built so that §8.12.18's mandatory parts cannot be
 * omitted.
 *
 * > "PKCE S256 mandatory … no implicit flow."
 *
 * **Mandatory** is implemented as *absent from the signature*. There is no
 * `$usePkce`, no `$responseType` and no `$codeChallengeMethod` parameter:
 * `response_type` is the literal `code`, `code_challenge_method` is the literal
 * `S256`, and the challenge is derived from a verifier the caller must supply.
 * A driver cannot build a request without PKCE because this class cannot build
 * one, and this class is the only thing that builds one.
 *
 * That is the difference between a validated option and a structural
 * guarantee, and §8.12.18's "not driver-optional" is asking for the second.
 *
 * 🛑 **`redirect_uri` is one fixed URL for each binding, on the dashboard
 * origin**, not the reader's documentation host. For each binding, because the
 * address is what says which provider answered (RFC 9700 §4.4, RM-439). ADR 0008 measured exactly this on Keycloak
 * 26.0.8: one registered callback served readers arriving from two different
 * custom domains, and an *unregistered* per-domain URI was correctly refused —
 * so a per-domain design would need every custom domain registered with every
 * provider. The originating domain travels in `state` instead, where
 * {@see OidcExchange} treats it as an index into a stored row rather than as a
 * URL.
 */
final readonly class AuthorisationRequest
{
    private const string CALLBACK_PATH = '/_/auth/oidc/callback';

    /**
     * 🛑 The scopes DocUp asks for, and nothing more.
     *
     * `openid` because it is what makes this OIDC rather than OAuth. `profile`
     * for the display label an operator sees in a session inventory — and
     * **not** `email`: §8.12.1 says "email MUST NEVER be used for linking or
     * lookup", and a scope DocUp does not need is personal data DocUp should
     * not be holding (§8.22's minimisation, and a third-country transfer
     * question it need not answer).
     *
     * Groups are requested per binding, because the claim's name is a provider
     * decision — Keycloak says `groups`, Entra says `roles` — so the scope that
     * carries it is configuration rather than a constant.
     *
     * @var list<string>
     */
    public const array BASE_SCOPES = ['openid', 'profile'];

    /**
     * Build the URL to send the reader to.
     *
     * @param  string  $state  the opaque index into the stored exchange
     * @param  string  $nonce  single-use, checked against the id_token
     * @param  string  $verifier  the PKCE verifier; the challenge is derived
     * @param  list<string>  $extraScopes  the binding's group scope, if any
     *
     * @throws OidcRefused
     */
    public static function url(
        ProviderMetadata $metadata,
        string $clientId,
        string $redirectUri,
        string $state,
        string $nonce,
        string $verifier,
        array $extraScopes = [],
    ): string {
        /*
         * 🛑 RFC 7636 §4.1: 43 to 128 characters from the unreserved set. A
         * short verifier is a weak one, so the floor is checked rather than
         * assumed — {@see OidcExchange::open()} generates 128, and this is what
         * would catch a future caller that generated its own.
         */
        if (strlen($verifier) < 43 || preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1) {
            throw OidcRefused::of(
                OidcRejection::PkceMissing,
                'the PKCE verifier is not 43-128 unreserved characters (RFC 7636 §4.1)',
            );
        }

        /*
         * 🛑 S256, computed here. RFC 7636 §4.2: BASE64URL(SHA256(ASCII(
         * verifier))). The `plain` method is not implemented — not disabled, not
         * discouraged: there is no branch that could select it.
         */
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $scopes = self::BASE_SCOPES;

        foreach ($extraScopes as $scope) {
            if ($scope !== '' && ! in_array($scope, $scopes, true)) {
                $scopes[] = $scope;
            }
        }

        $parameters = [
            /* 🛑 `code`, literally. §8.12.18: "no implicit flow". */
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', $scopes),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $challenge,
            /* 🛑 `S256`, literally. §8.12.18: "PKCE S256 mandatory". */
            'code_challenge_method' => 'S256',
            /*
             * 🛑 `response_mode=query`, stated rather than defaulted.
             *
             * The code flow's default is already `query`, so this changes
             * nothing today — and that is the point: it closes the door on a
             * provider or a proxy choosing `fragment`, where the code would
             * never reach the server and a reader would see a silent failure.
             * It is also the parameter an attacker would add if they could.
             */
            'response_mode' => 'query',
        ];

        /*
         * 🛑 The endpoint's own query is **merged**, not clobbered.
         *
         * RFC 6749 §3.1 allows an authorization endpoint to carry a query
         * string, and some providers use one. Appending `?` blindly would
         * produce two, and appending `&` blindly breaks an endpoint without
         * one — but the interesting case is the third: a provider's own
         * parameter must not be able to shadow one DocUp sets, so DocUp's are
         * merged *over* theirs.
         */
        $parts = parse_url($metadata->authorizationEndpoint);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw OidcRefused::of(
                OidcRejection::DiscoveryFailed,
                'the authorization endpoint is not a usable URL',
            );
        }

        $existing = [];

        if (isset($parts['query'])) {
            parse_str($parts['query'], $existing);
        }

        $query = http_build_query(array_merge($existing, $parameters), '', '&', PHP_QUERY_RFC3986);

        $base = $parts['scheme'].'://'.$parts['host']
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '');

        return $base.'?'.$query;
    }

    /** The binding setting that says where its provider answers. Written by DocUp, never by a person. */
    public const string CALLBACK = 'callback';

    /** Its value for a binding whose provider answers at an address of the binding's own. */
    public const string OWN_CALLBACK = 'own';

    /**
     * The address a binding's provider sends its answer to (§8.12.18, ADR 0008).
     *
     * 🛑 **One for each binding** (RM-439). With one for the whole installation,
     * an answer said nothing about which provider sent it. A project
     * administrator could run a provider of their own, send a reader who had
     * begun with it on to another tenant's provider, and be handed that tenant's
     * code by DocUp, to exchange for a session as the reader. This is the mix-up
     * attack of RFC 9700 section 4.4, and PKCE does not stop it.
     *
     * A binding made before that keeps the shared address only where its
     * provider names itself in every answer (RFC 9207), which tells them apart
     * as well. Where it does not, the binding answers at its own address, and
     * nobody signs in until that is registered at the provider.
     *
     * @throws OidcRefused when the dashboard origin is not configured
     */
    public static function callbackFor(BindingContext $binding, ProviderMetadata $metadata): string
    {
        return self::usesOwnCallback($binding, $metadata)
            ? self::ownCallback($binding->id)
            : self::sharedCallback();
    }

    /**
     * The address to register at the provider for one binding.
     *
     * @param  string  $bindingId  raw 16 bytes
     *
     * @throws OidcRefused when the dashboard origin is not configured
     */
    public static function ownCallback(string $bindingId): string
    {
        $path = LocalPath::of(self::CALLBACK_PATH.'/'.Uuid::toText($bindingId))
            ?? throw OidcRefused::of(OidcRejection::ConfigInvalid, 'the binding has no address of its own');

        return 'https://'.self::dashboard().$path;
    }

    /**
     * 🛑 Refuse an answer that did not come from the provider the sign-in was
     * begun with. Called before the code is sent anywhere, which is the whole
     * of the defence: every later check passes on a stolen code, because the
     * token it buys really is from the provider it names.
     *
     * The address names a binding only to be compared with the one the stored
     * request names. It never chooses one.
     *
     * @param  string|null  $answeredAt  the binding in the callback's address, as UUID text; null for the shared address
     * @param  string|null  $issuer  the `iss` parameter of the answer (RFC 9207)
     *
     * @throws OidcRefused with {@see OidcRejection::AnsweredElsewhere}
     */
    public static function assertAnsweredBy(BindingContext $binding, ProviderMetadata $metadata, ?string $answeredAt, ?string $issuer): void
    {
        $expected = self::usesOwnCallback($binding, $metadata) ? Uuid::toText($binding->id) : null;

        $refusal = match (true) {
            $answeredAt !== $expected => 'the answer came to another binding\'s address',
            $issuer !== null && ! hash_equals($metadata->issuer, $issuer) => 'the answer names another provider',
            $issuer === null && $metadata->namesItself => 'the answer does not name its provider, and this provider always does',
            default => null,
        };

        if ($refusal !== null) {
            throw OidcRefused::of(OidcRejection::AnsweredElsewhere, $refusal);
        }
    }

    private static function usesOwnCallback(BindingContext $binding, ProviderMetadata $metadata): bool
    {
        return $binding->string(self::CALLBACK) === self::OWN_CALLBACK || ! $metadata->namesItself;
    }

    /**
     * The address every binding shared until RM-439.
     *
     * @throws OidcRefused when the dashboard origin is not configured
     */
    private static function sharedCallback(): string
    {
        return 'https://'.self::dashboard().self::CALLBACK_PATH;
    }

    /**
     * The dashboard's host, which every callback address is on.
     *
     * 🛑 Built from `docup.origins.app` rather than from the request, for the
     * reason §8.12.10 gives about return URLs: a `redirect_uri` taken from the
     * request is a `redirect_uri` the reader chooses, and the provider's
     * allowlist is the only thing that would catch it — which is to say, the
     * security of DocUp's callback would depend on somebody else's
     * configuration being right.
     *
     * @throws OidcRefused
     */
    private static function dashboard(): string
    {
        $host = config('docup.origins.app');

        if (! is_string($host) || $host === '') {
            throw OidcRefused::of(
                OidcRejection::ConfigInvalid,
                'the dashboard origin is not configured, so there is no callback URL',
            );
        }

        /*
         * `docup.origins.app` is a **host**, not a URL: a schemeless `Location` header
         * built from it is read by browsers as a path. So both callers write the scheme.
         */
        return $host;
    }
}
