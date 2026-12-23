<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Oidc;

use App\Auth\Providers\Oidc\IdTokenVerifier;
use App\Auth\Providers\Oidc\OidcRefused;
use App\Auth\Providers\Oidc\OidcRejection;
use App\Auth\Providers\Oidc\ProviderMetadata;
use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 The discovery document's own validation (§8.12.18, ASVS 5.0.0 V10.5.3,
 * V10.2.2 and V10.4.6).
 *
 * `ProviderMetadata::fromDocument()` was written with every check V10 asks of
 * a relying party - the issuer compared against the URL it was fetched from,
 * an algorithm allowlist intersected rather than adopted, S256 required where
 * the field is present, HTTPS endpoints with no fragment - and **not one of
 * them had a test**. The ASVS matrix found it while mapping V10.5.3, which
 * asks the question in the standard's words: does the client
 * reject metadata whose issuer does not exactly match the configured one?
 *
 * The code did. Nothing would have told anybody if it stopped. A true-but-
 * unasserted property cannot carry an evidence claim, which is the whole
 * difference between a product that is secure and one that can show it.
 *
 * Each test below is a mix-up or downgrade attack in one call: the issuer
 * check is the defence against a provider claiming to be another provider, and
 * the algorithm intersection is the defence against a document that advertises
 * `none`.
 */
final class ProviderMetadataTest extends TestCase
{
    private const string ISSUER = 'https://idp.example.test';

    /**
     * 🛑 OpenID Connect Discovery §4.3, and the reason V10.5.3 exists.
     *
     * Without this check a provider could declare any issuer it liked, and
     * DocUp's later exact-`iss` comparison on the ID token would be comparing
     * against a value the wrong party chose - so the mix-up defence would be
     * verifying the attacker's own claim.
     */
    public function test_a_document_declaring_another_issuer_is_refused(): void
    {
        $this->assertRefusedWith(
            OidcRejection::DiscoveryFailed,
            $this->document(['issuer' => 'https://attacker.example.test']),
        );
    }

    /**
     * 🛑 And an issuer that merely LOOKS like the configured one is refused
     * too, which is the case a `str_contains` or a prefix match would admit.
     */
    public function test_a_near_miss_issuer_is_refused(): void
    {
        foreach ([
            self::ISSUER.'/',
            self::ISSUER.'.attacker.test',
            'https://idp.example.test:443',
            strtoupper(self::ISSUER),
            ' '.self::ISSUER,
        ] as $issuer) {
            $this->assertRefusedWith(
                OidcRejection::DiscoveryFailed,
                $this->document(['issuer' => $issuer]),
                'accepted an issuer that is not byte-identical: '.$issuer,
            );
        }
    }

    /**
     * 🛑 RM-501: an issuer that ends in a slash, as Auth0's and authentik's
     * do, is compared exactly as configured, so it is accepted; and a
     * mismatch that is only that slash is named in the refusal.
     */
    public function test_an_issuer_ending_in_a_slash_is_compared_exactly(): void
    {
        $slashed = self::ISSUER.'/app/';
        $metadata = ProviderMetadata::fromDocument($this->document(['issuer' => $slashed]), $slashed);
        $this->assertSame($slashed, $metadata->issuer);

        try {
            ProviderMetadata::fromDocument($this->document(['issuer' => $slashed]), rtrim($slashed, '/'));
            $this->fail('a slashless configuration matched a slashed document');
        } catch (OidcRefused $refused) {
            $this->assertSame(OidcRejection::DiscoveryFailed, $refused->rejection);
            $this->assertStringContainsString('only by a final slash', $refused->getMessage());
        }
    }

    /** The agreeing case, so the refusals above mean something. */
    public function test_a_matching_document_is_accepted(): void
    {
        $metadata = ProviderMetadata::fromDocument($this->document(), self::ISSUER);

        $this->assertSame(self::ISSUER, $metadata->issuer);
        $this->assertSame('https://idp.example.test/authorize', $metadata->authorizationEndpoint);
        $this->assertSame(['S256'], $metadata->codeChallengeMethods);
    }

    /**
     * 🛑 The algorithm set is DocUp's, intersected with the provider's - never
     * the provider's.
     *
     * A document advertising `none` must not be able to put `none` in the
     * allowlist. The intersection makes that structural rather than a check
     * somebody could forget: `none` is not in DocUp's list, so it cannot
     * survive the intersection however the document is written.
     */
    public function test_the_algorithm_set_is_intersected_and_never_adopted(): void
    {
        $metadata = ProviderMetadata::fromDocument(
            $this->document([
                'id_token_signing_alg_values_supported' => ['none', 'HS256', 'RS256', 'ES384', 'ES512'],
            ]),
            self::ISSUER,
        );

        // ES512 is gone too: the JWT library cannot verify it (RM-788, B05-18).
        $this->assertSame(['RS256', 'ES384'], $metadata->algorithms);
        $this->assertNotContains('none', $metadata->algorithms);
        $this->assertNotContains('HS256', $metadata->algorithms);
    }

    /** 🛑 Every algorithm DocUp accepts is one its JWT library can verify (RM-788, B05-18). */
    public function test_every_accepted_algorithm_is_one_the_library_verifies(): void
    {
        foreach (IdTokenVerifier::ALGORITHMS as $algorithm) {
            $this->assertArrayHasKey($algorithm, JWT::$supported_algs, $algorithm.' is accepted and cannot be verified');
        }
    }

    /** A provider with nothing in common with DocUp's list is refused, not defaulted. */
    public function test_a_document_advertising_no_acceptable_algorithm_is_refused(): void
    {
        $this->assertRefusedWith(
            OidcRejection::AlgorithmNotAllowed,
            $this->document(['id_token_signing_alg_values_supported' => ['none', 'HS256']]),
        );
    }

    /**
     * An omitted algorithm field falls back to DocUp's own allowlist.
     *
     * Discovery makes the field required and real providers omit it, so
     * refusing outright would be unhelpful - and the fallback is the safe
     * direction, because the token's own `alg` is still checked against the
     * same list.
     */
    public function test_an_omitted_algorithm_field_falls_back_to_docups_own_list(): void
    {
        $document = $this->document();
        unset($document['id_token_signing_alg_values_supported']);

        $this->assertSame(
            IdTokenVerifier::ALGORITHMS,
            ProviderMetadata::fromDocument($document, self::ISSUER)->algorithms,
        );
    }

    /**
     * 🛑 V10.4.6: `plain` is not PKCE.
     *
     * A provider advertising only `plain` is one DocUp cannot use, and finding
     * that out from the configuration probe rather than at a reader's first
     * login is the difference between a configuration error and an outage.
     */
    public function test_a_provider_advertising_only_plain_pkce_is_refused(): void
    {
        $this->assertRefusedWith(
            OidcRejection::PkceMissing,
            $this->document(['code_challenge_methods_supported' => ['plain']]),
        );
    }

    /**
     * Every endpoint is an absolute HTTPS URL, and a query is permitted on the
     * authorization endpoint alone.
     *
     * 🛑 The token endpoint carries the client secret, so `http` there would
     * put it on the wire in clear; and a pre-loaded query on the token or JWKS
     * endpoint buys nothing while giving a document a way to shadow a
     * parameter DocUp sets.
     */
    public function test_every_endpoint_must_be_an_https_url(): void
    {
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            foreach ([
                'http://idp.example.test/x',
                '/relative/path',
                'https://idp.example.test/x#fragment',
                'not a url at all',
            ] as $value) {
                $this->assertRefusedWith(
                    OidcRejection::DiscoveryFailed,
                    $this->document([$key => $value]),
                    $key.' accepted '.$value,
                );
            }
        }

        // A query is legal on the authorization endpoint (RFC 6749 §3.1)...
        $metadata = ProviderMetadata::fromDocument(
            $this->document(['authorization_endpoint' => 'https://idp.example.test/authorize?tenant=a']),
            self::ISSUER,
        );
        $this->assertStringContainsString('tenant=a', $metadata->authorizationEndpoint);

        // ...and refused everywhere else.
        foreach (['token_endpoint', 'jwks_uri'] as $key) {
            $this->assertRefusedWith(
                OidcRejection::DiscoveryFailed,
                $this->document([$key => 'https://idp.example.test/x?a=b']),
                $key.' accepted a query string',
            );
        }
    }

    /** A document missing a required field is a refusal with a reason. */
    public function test_a_document_missing_a_required_field_is_refused(): void
    {
        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            $document = $this->document();
            unset($document[$key]);

            $this->assertRefusedWith(
                OidcRejection::DiscoveryFailed,
                $document,
                'a document with no `'.$key.'` was accepted',
            );
        }
    }

    /**
     * A valid discovery document, with any field overridden.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function document(array $overrides = []): array
    {
        return [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => 'https://idp.example.test/authorize',
            'token_endpoint' => 'https://idp.example.test/token',
            'jwks_uri' => 'https://idp.example.test/jwks',
            'id_token_signing_alg_values_supported' => ['RS256'],
            'code_challenge_methods_supported' => ['S256'],
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function assertRefusedWith(
        OidcRejection $expected,
        array $document,
        string $message = '',
    ): void {
        try {
            ProviderMetadata::fromDocument($document, self::ISSUER);
        } catch (OidcRefused $refused) {
            $this->assertSame($expected, $refused->rejection, $message);

            return;
        }

        $this->fail($message !== '' ? $message : 'the document was accepted and should not have been');
    }
}
