<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\Oidc;

use App\OAuth\AssertionReplays;

/**
 * 🛑 §8.24.12: an Identity Assertion JWT Authorization Grant (ID-JAG), checked
 * against the binding whose provider signed it.
 *
 * MCP's `enterprise-managed-authorization` extension, revision 2026-07-28,
 * and draft-ietf-oauth-identity-assertion-authz-grant-04, called draft-04 here (draft-04 §4.4.1).
 *
 * Unlike an id_token, an ID-JAG is not addressed to DocUp's client at the
 * provider. Any application the provider serves may ask it for one, so who may
 * is the provider's policy, and what DocUp checks is that the provider said
 * yes to this client, for this endpoint, for reading.
 *
 * Single use is not here: it needs a write ({@see AssertionReplays}).
 */
final readonly class IdentityAssertionVerifier
{
    /** The header `typ` draft-04 §3.1 requires, so no other token the provider signs can stand in for one. */
    public const string TYPE = 'oauth-id-jag+jwt';

    /** §8.12.18's skew for an assertion: at most 120 seconds. */
    public const int LEEWAY_SECONDS = 120;

    /** The longest an assertion may be good for, from `iat` to `exp`. */
    public const int MAX_LIFETIME_SECONDS = 300;

    /** @param  JwksStore  $keys  the provider's keys, as for its id_tokens */
    public function __construct(private JwksStore $keys) {}

    /**
     * Verify an ID-JAG and return its claims.
     *
     * @param  string  $bindingId  raw 16 bytes
     * @param  string  $audience  DocUp's issuer (§8.24.10)
     * @param  string  $clientId  the client that authenticated this request
     * @param  string  $resource  the MCP endpoint the token would be for
     * @param  string  $scope  the scope the assertion must grant
     * @return array{claims: array<string, mixed>, issuer: string, jti: string, expires: int}
     *
     * @throws OidcRefused
     */
    public function claimsFor(
        #[\SensitiveParameter]
        string $assertion,
        string $bindingId,
        ProviderMetadata $metadata,
        string $audience,
        string $clientId,
        string $resource,
        string $scope,
    ): array {
        ['claims' => $claims, 'type' => $type] = (new ProviderSignature($this->keys))->verified($assertion, $bindingId, $metadata, self::LEEWAY_SECONDS);

        // RFC 7515 §4.1.9: a media type, so case and an `application/` prefix do not matter.
        if (preg_replace('#^application/#', '', strtolower((string) $type)) !== self::TYPE) {
            throw OidcRefused::of(OidcRejection::AssertionTypeMismatch, 'the header `typ` is not '.self::TYPE);
        }

        if (! self::is($claims['iss'] ?? null, $metadata->issuer)) {
            throw OidcRefused::of(OidcRejection::IssuerMismatch, 'the assertion names another issuer');
        }

        // 🛑 draft-04 §4.4.1: exactly one audience. A second would be a server that could replay it here.
        if (! self::is(self::only($claims['aud'] ?? null), $audience)) {
            throw OidcRefused::of(OidcRejection::AudienceMismatch, 'the assertion is not for this authorization server alone');
        }

        if (! self::is($claims['client_id'] ?? null, $clientId)) {
            throw OidcRefused::of(OidcRejection::ClientMismatch, 'the assertion was issued to another client');
        }

        if (! in_array($resource, self::strings($claims['resource'] ?? null), true)) {
            throw OidcRefused::of(OidcRejection::ResourceMismatch, 'the assertion is for another endpoint');
        }

        $granted = $claims['scope'] ?? null;

        if (! is_string($granted) || ! in_array($scope, explode(' ', $granted), true)) {
            throw OidcRefused::of(OidcRejection::ScopeMissing, 'the provider did not grant '.$scope);
        }

        /*
         * 🛑 draft-04 §6.3: at an issuer with several tenants a `sub` is unique
         * only beside its `tenant`, and every tenant's administrator can have
         * assertions issued. A binding names an issuer and no tenant, so
         * accepting one would let another company's people in.
         */
        if (array_key_exists('tenant', $claims)) {
            throw OidcRefused::of(OidcRejection::TenantUnsupported, 'the issuer serves several tenants');
        }

        // draft-04 §9.8.1.2.2: bound to a key the client must prove it holds, which DocUp cannot ask for.
        if (array_key_exists('cnf', $claims)) {
            throw OidcRefused::of(OidcRejection::ProofRequired, 'the assertion requires proof of possession');
        }

        $expires = self::expiry($claims);
        $jti = $claims['jti'] ?? null;

        if (! is_string($jti) || $jti === '') {
            throw OidcRefused::of(OidcRejection::TokenMalformed, 'the assertion carries no `jti`, so it could be used twice');
        }

        // 🛑 §8.12.1: never replaced by `email`.
        if (! is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw OidcRefused::of(OidcRejection::SubjectMissing, 'the assertion carries no `sub`');
        }

        return ['claims' => $claims, 'issuer' => $metadata->issuer, 'jti' => $jti, 'expires' => $expires];
    }

    /**
     * The one endpoint an assertion says it is for, read **without** verifying
     * anything, or null when it names none or several.
     *
     * 🛑 An index and never an answer: MCP's token request carries no
     * `resource`, so this is how DocUp knows whose provider to check the
     * assertion against. {@see self::claimsFor()} then checks this very value.
     */
    public static function claimedResource(string $assertion): ?string
    {
        $payload = base64_decode(strtr(explode('.', $assertion)[1] ?? '', '-_', '+/'), true);
        $claims = is_string($payload) ? json_decode($payload, true, 32) : null;

        return is_array($claims) ? self::only($claims['resource'] ?? null) : null;
    }

    /**
     * `exp`, once it and `iat` are present and close enough together. That
     * neither is past or in the future is the signature check's to say.
     *
     * @param  array<string, mixed>  $claims
     *
     * @throws OidcRefused
     */
    private static function expiry(array $claims): int
    {
        $expires = $claims['exp'] ?? null;
        $issued = $claims['iat'] ?? null;

        if (! is_int($expires) || ! is_int($issued)) {
            throw OidcRefused::of(OidcRejection::TokenExpired, 'the assertion carries no `exp` or no `iat`');
        }

        // Absent in effect: the library skips a time that is zero.
        if ($expires + self::LEEWAY_SECONDS <= time()) {
            throw OidcRefused::of(OidcRejection::TokenExpired, 'the assertion has expired');
        }

        if ($expires - $issued > self::MAX_LIFETIME_SECONDS) {
            throw OidcRefused::of(OidcRejection::LifetimeTooLong, 'the assertion is good for more than '.self::MAX_LIFETIME_SECONDS.' seconds');
        }

        return $expires;
    }

    private static function is(mixed $claimed, string $expected): bool
    {
        return is_string($claimed) && hash_equals($expected, $claimed);
    }

    /** A claim that is one string, or a list of exactly one. */
    private static function only(mixed $claim): ?string
    {
        $values = self::strings($claim);

        return count($values) === 1 ? $values[0] : null;
    }

    /** @return list<string> a claim that is a string or a list of them; nothing when any entry is not one */
    private static function strings(mixed $claim): array
    {
        $values = is_array($claim) ? array_values($claim) : [$claim];
        $strings = array_values(array_filter($values, is_string(...)));

        return count($strings) === count($values) ? $strings : [];
    }
}
