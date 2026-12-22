<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\Oidc;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\SignatureInvalidException;

/**
 * 🛑 §8.12.18's algorithm allowlist, `kid` pinning and signature, for every
 * token a binding's provider signs: an id_token ({@see IdTokenVerifier}) and
 * an ID-JAG ({@see IdentityAssertionVerifier}, §8.24.12).
 *
 * One copy, because a check added for one kind of token and not the other
 * would leave the other as the way in. It says who signed the token and that
 * its times hold, and nothing about whom it is for: each caller checks that.
 */
final readonly class ProviderSignature
{
    /** @param  JwksStore  $keys  the issuer's key for a token's `kid` and algorithm */
    public function __construct(private JwksStore $keys) {}

    /**
     * The claims of a token this provider signed, and how it was signed.
     *
     * 🛑 The order is the interesting part, and it is **cheapest-and-most-
     * structural first**: the header is parsed and the algorithm checked before
     * any key is fetched, so a token with `alg: none` costs no outbound request
     * and no signature verification. A verifier that fetched the key first
     * would make every malformed token an egress event.
     *
     * @param  string  $bindingId  raw 16 bytes
     * @param  int  $leeway  seconds of clock skew allowed
     * @return array{claims: array<string, mixed>, algorithm: string, type: string|null} `type` is the header's `typ`
     *
     * @throws OidcRefused
     */
    public function verified(string $token, string $bindingId, ProviderMetadata $metadata, int $leeway): array
    {
        ['type' => $type, 'algorithm' => $algorithm, 'kid' => $kid] = self::header($token);

        /*
         * 🛑 §8.12.18's allowlist, applied to the token's own claim about
         * itself, before anything else. `alg: none` dies here — and so does
         * `alg: HS256`, which is the one an attacker picks when they have the
         * public key.
         */
        if (! in_array($algorithm, IdTokenVerifier::ALGORITHMS, true)) {
            throw OidcRefused::of(
                OidcRejection::AlgorithmNotAllowed,
                'the token declares `'.$algorithm.'`',
            );
        }

        /*
         * And against what this provider says it signs with. A token claiming
         * ES512 from a provider advertising only RS256 is not a token this
         * provider issued.
         */
        if (! in_array($algorithm, $metadata->algorithms, true)) {
            throw OidcRefused::of(
                OidcRejection::AlgorithmNotAllowed,
                'the provider does not advertise `'.$algorithm.'`',
            );
        }

        if ($kid === null) {
            /*
             * 🛑 A missing `kid` is {@see OidcRejection::KeyNotPinned}, not a
             * malformed token, and the distinction is the requirement: "JWKS
             * pinned by `kid`" cannot be satisfied by a token that names no
             * key. Trying every published key instead — which some libraries
             * do — gives an attacker as many signature attempts as the
             * provider has keys.
             */
            throw OidcRefused::of(
                OidcRejection::KeyNotPinned,
                'the token header names no `kid`, so it cannot be pinned',
            );
        }

        $key = $this->keys->keyFor($bindingId, $metadata->jwksUri, $kid, $algorithm);

        /*
         * 🛑 `JWT::$leeway` is a **static** property on the library, so it is
         * set and restored around the call. Left set, it would widen the skew
         * for DocUp's own grant verifier (§8.12.11, which runs with
         * `LEEWAY = 0`) depending on request order — a cross-contamination
         * between two verifiers that share nothing but a library.
         */
        $previousLeeway = JWT::$leeway;
        JWT::$leeway = $leeway;

        try {
            $decoded = JWT::decode($token, $key);
        } catch (ExpiredException $e) {
            throw OidcRefused::of(OidcRejection::TokenExpired, 'the token has expired');
        } catch (BeforeValidException $e) {
            throw OidcRefused::of(OidcRejection::TokenExpired, 'the token is not yet valid');
        } catch (SignatureInvalidException $e) {
            throw OidcRefused::of(OidcRejection::SignatureInvalid, 'the signature does not verify');
        } catch (\Throwable $e) {
            /*
             * Everything else the library raises is a shape problem: a
             * segment that is not base64url, a claim set that is not an
             * object, an algorithm/key mismatch it caught itself.
             */
            throw OidcRefused::of(OidcRejection::TokenMalformed, 'the token would not decode');
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        /*
         * 🛑 A cast, not a JSON round trip. `JWT::decode()` returns a
         * `stdClass` (JWT.php:86), so casting gives string keys **by
         * construction** — which is both faster and the reason the claim
         * accessors below can be typed `array<string, mixed>` honestly. The
         * first version re-encoded and decoded, which produced
         * `array<mixed, mixed>`: a JSON array decodes to integer keys, so the
         * analyser was right to refuse it and a payload that was a JSON array
         * would have reached the accessors.
         */
        $claims = (array) $decoded;

        return ['claims' => $claims, 'algorithm' => $algorithm, 'type' => $type];
    }

    /**
     * The token's header, decoded without trusting it.
     *
     * 🛑 Parsed by hand rather than by the library, because the library's
     * parse is bound up with verification and this has to happen *before* a key
     * is chosen. Nothing read here is trusted — it selects a key and an
     * algorithm, both of which are then checked against the provider's own
     * published facts.
     *
     * @return array{type: string|null, algorithm: string, kid: string|null}
     *
     * @throws OidcRefused
     */
    private static function header(string $token): array
    {
        $segments = explode('.', $token);

        /*
         * 🛑 Exactly three segments. Two is an unsigned JWS — the serialisation
         * `alg: none` produces — and five is JWE, which §8.12.18 does not
         * provide for and which DocUp has no decryption key for anyway.
         */
        if (count($segments) !== 3) {
            throw OidcRefused::of(
                count($segments) === 2 ? OidcRejection::AlgorithmNotAllowed : OidcRejection::TokenMalformed,
                'the token has '.count($segments).' segments, not three',
            );
        }

        if ($segments[2] === '') {
            /*
             * 🛑 An empty signature with three segments is the other `alg:
             * none` serialisation, and it is reported as the algorithm refusal
             * rather than as a bad signature — because that is what an operator
             * reading the audit chain needs to see.
             */
            throw OidcRefused::of(OidcRejection::AlgorithmNotAllowed, 'the token carries an empty signature');
        }

        $raw = base64_decode(strtr($segments[0], '-_', '+/'), true);

        if ($raw === false) {
            throw OidcRefused::of(OidcRejection::TokenMalformed, 'the header is not base64url');
        }

        $header = json_decode($raw, true);

        if (! is_array($header)) {
            throw OidcRefused::of(OidcRejection::TokenMalformed, 'the header is not a JSON object');
        }

        $algorithm = $header['alg'] ?? null;

        if (! is_string($algorithm) || $algorithm === '') {
            throw OidcRefused::of(OidcRejection::AlgorithmNotAllowed, 'the header declares no `alg`');
        }

        $kid = $header['kid'] ?? null;

        $type = $header['typ'] ?? null;

        return [
            'type' => is_string($type) ? $type : null,
            'algorithm' => $algorithm,
            'kid' => is_string($kid) && $kid !== '' ? $kid : null,
        ];
    }
}
