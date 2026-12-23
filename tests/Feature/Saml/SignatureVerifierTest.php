<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Saml;

use App\Auth\Providers\Saml\SafeXml;
use App\Auth\Providers\Saml\SamlRefused;
use App\Auth\Providers\Saml\SamlRejection;
use App\Auth\Providers\Saml\SignatureVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use Tests\Support\HostileSamlResponses;
use Tests\TestCase;

/**
 * 🛑 §8.12.18's signature rules, and the one that justifies the design.
 *
 * > "signature required on Response **and** Assertion"
 *
 * The test that matters here is {@see self::test_a_wrapped_signature_is_refused()}.
 * Its fixture carries a **genuinely valid** signature — verified in this file,
 * explicitly, before the refusal is asserted — over an element that is not the
 * one whose claims would be read. A service provider that asks "is this
 * document signed" passes that fixture and is vulnerable.
 *
 * 🛑 Which is why the valid case is asserted first in every test that can:
 * a verifier that refused everything would pass a hostile-input suite
 * perfectly.
 */
final class SignatureVerifierTest extends TestCase
{
    private HostileSamlResponses $idp;

    private SignatureVerifier $verifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->idp = new HostileSamlResponses;
        $this->verifier = new SignatureVerifier;
    }

    // ------------------------------------------------- the case that works

    /** A properly signed Response and Assertion both verify. */
    public function test_a_valid_signature_verifies_on_both_elements(): void
    {
        $document = SafeXml::parse($this->idp->valid());

        $response = $document->documentElement;

        $this->assertNotNull($response);

        $this->verifier->assertCovers($response, $this->idp->certificate());

        $assertion = SafeXml::child($response, HostileSamlResponses::ASSERTION, 'Assertion');

        $this->assertNotNull($assertion);

        $this->verifier->assertCovers($assertion, $this->idp->certificate());
    }

    /**
     * 🛑 RM-108: every allow-listed SignatureMethod verifies, on both elements.
     *
     * The verifier's key was fixed at RSA-SHA256 and xmlseclibs refuses a
     * method the key does not match, so five of the six advertised
     * algorithms failed every sign-in.
     */
    #[DataProvider('allowedAlgorithms')]
    public function test_every_allowed_signature_algorithm_verifies(string $algorithm): void
    {
        $idp = new HostileSamlResponses($algorithm);
        $response = SafeXml::parse($idp->valid())->documentElement;

        $this->assertNotNull($response);
        $this->verifier->assertCovers($response, $idp->certificate());

        $assertion = SafeXml::child($response, HostileSamlResponses::ASSERTION, 'Assertion');

        $this->assertNotNull($assertion);
        $this->verifier->assertCovers($assertion, $idp->certificate());
    }

    /** @return array<string, array{string}> */
    public static function allowedAlgorithms(): array
    {
        $cases = [];

        foreach (SignatureVerifier::SIGNATURE_ALGORITHMS as $algorithm) {
            $cases[substr($algorithm, (int) strrpos($algorithm, '#') + 1)] = [$algorithm];
        }

        return $cases;
    }

    /**
     * An ECDSA signature checked against the binding's RSA certificate is a
     * signature that does not verify, not an error: the method picks the
     * key's algorithm, the certificate still decides whose key it is.
     */
    public function test_an_ecdsa_signature_against_an_rsa_certificate_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::SignatureInvalid,
            (new HostileSamlResponses(XMLSecurityKey::ECDSA_SHA256))->valid(),
            fn ($response) => $response,
            'a method naming a key type the certificate is not must not verify',
        );
    }

    // --------------------------------------------- §17's signature cases

    /** 🛑 `saml-001`: a stripped signature. */
    public function test_a_stripped_signature_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::SignatureMissing,
            $this->idp->unsigned(),
            fn ($response) => $response,
            '🛑 §8.12.18: a signature is required, not merely checked when present',
            message: 'no enveloped signature on <Response>',
        );
    }

    /**
     * 🛑 `saml-002`: the Response is signed and the Assertion is not.
     *
     * The case that makes §8.12.18's "**and**" load-bearing. A verifier that
     * accepted either signature alone would read every claim from an unsigned
     * element.
     */
    public function test_an_unsigned_assertion_under_a_signed_response_is_refused(): void
    {
        $document = SafeXml::parse($this->idp->response_signed_assertion_unsigned());
        $response = $document->documentElement;

        $this->assertNotNull($response);

        /* The Response's own signature is fine. */
        $this->verifier->assertCovers($response, $this->idp->certificate());

        $assertion = SafeXml::child($response, HostileSamlResponses::ASSERTION, 'Assertion');

        $this->assertNotNull($assertion);

        try {
            $this->verifier->assertCovers($assertion, $this->idp->certificate());
            $this->fail('an unsigned assertion verified');
        } catch (SamlRefused $refused) {
            $this->assertSame(SamlRejection::SignatureMissing, $refused->rejection);
            $this->assertSame('no enveloped signature on <Assertion>', $refused->getMessage());
        }
    }

    /**
     * 🛑 `saml-003`: signature wrapping, and the fixture's signature is
     * **genuinely valid**.
     *
     * This test proves three things in order, and the order is the argument:
     *
     * 1. the hidden assertion's signature **verifies** — so this is not a
     *    broken document that any verifier would reject;
     * 2. the element a service provider would read from carries **different**
     *    claims;
     * 3. DocUp refuses it as {@see SamlRejection::SignatureWrapped}.
     *
     * Without (1) the test would pass against a verifier with no wrapping
     * defence at all, because the signature check would fail first and the
     * wrapping would never be reached.
     */
    public function test_a_wrapped_signature_is_refused(): void
    {
        $document = SafeXml::parse($this->idp->signature_wrapping());
        $response = $document->documentElement;

        $this->assertNotNull($response);

        /* 1. The genuine signature is hidden in <Extensions> — and it is genuine. */
        $extensions = SafeXml::child($response, HostileSamlResponses::PROTOCOL, 'Extensions');

        $this->assertNotNull($extensions, 'the fixture should hide the signed assertion');

        $hidden = SafeXml::child($extensions, HostileSamlResponses::ASSERTION, 'Assertion');

        $this->assertNotNull($hidden);

        $this->verifier->assertCovers($hidden, $this->idp->certificate());

        /* 2. And the assertion a reader would be admitted by says somebody else. */
        $read = SafeXml::child($response, HostileSamlResponses::ASSERTION, 'Assertion');

        $this->assertNotNull($read);
        $this->assertNotSame(
            $hidden,
            $read,
            'the fixture should put a different assertion where claims are read from',
        );

        $nameId = $read->getElementsByTagNameNS(HostileSamlResponses::ASSERTION, 'NameID')->item(0);

        $this->assertNotNull($nameId);
        $this->assertStringContainsString('evil.test', $nameId->textContent);

        /*
         * 3. 🛑 And DocUp refuses it — because `assertCovers` asks whether a
         * signature covers **this** element, not whether the document is
         * signed.
         *
         * 🛑 As `SignatureMissing`, and that is the honest answer for *this*
         * variant: the attacker stripped the signature from the element DocUp
         * reads and hid it elsewhere, so the element has none. The test first
         * expected `SignatureWrapped` and was wrong — the variant that produces
         * that is the next test, where the forgery carries a copied signature
         * pointing at somebody else.
         */
        try {
            $this->verifier->assertCovers($read, $this->idp->certificate());
            $this->fail('🛑 a wrapped signature was accepted — the claims read were unsigned');
        } catch (SamlRefused $refused) {
            $this->assertSame(
                SamlRejection::SignatureMissing,
                $refused->rejection,
                '🛑 §17: the strip-and-hide variant is refused, with its own event',
            );
            $this->assertSame('no enveloped signature on <Assertion>', $refused->getMessage());
        }
    }

    /**
     * 🛑 The harder XSW variant: a signature **is** present on the read
     * element, and it references another one.
     *
     * The case `SignatureWrapped` exists for. The forgery carries a copy of the
     * genuine `<ds:Signature>`, so a verifier that asks "does this element have
     * a signature, and does it verify" gets `yes` twice — the signature is
     * real and the element it covers is still in the document. Only resolving
     * the reference and comparing it to the element being read catches it.
     */
    public function test_a_signature_referencing_another_element_is_refused(): void
    {
        $document = SafeXml::parse($this->idp->signature_wrapping_reference());
        $response = $document->documentElement;

        $this->assertNotNull($response);

        $read = SafeXml::child($response, HostileSamlResponses::ASSERTION, 'Assertion');

        $this->assertNotNull($read);
        $this->assertSame('assertion-forged', $read->getAttribute('ID'));

        /* The element DOES carry a signature — that is what makes this hard. */
        $this->assertNotNull(
            SafeXml::child($read, SignatureVerifier::DSIG, 'Signature'),
            'the fixture should put a signature on the forged assertion',
        );

        /* And the genuine assertion is still present for it to resolve to. */
        $extensions = SafeXml::child($response, HostileSamlResponses::PROTOCOL, 'Extensions');

        $this->assertNotNull($extensions);
        $this->assertNotNull(SafeXml::child($extensions, HostileSamlResponses::ASSERTION, 'Assertion'));

        try {
            $this->verifier->assertCovers($read, $this->idp->certificate());
            $this->fail('🛑 a signature referencing another element was accepted');
        } catch (SamlRefused $refused) {
            $this->assertSame(
                SamlRejection::SignatureWrapped,
                $refused->rejection,
                '🛑 §17: a wrapped signature gets its own audit event',
            );
            $this->assertSame('the signature references another element, not this <Assertion>', $refused->getMessage());
        }
    }

    /** 🛑 `saml-004`: an HMAC algorithm, which makes the key a shared secret. */
    public function test_a_symmetric_signature_algorithm_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::AlgorithmNotAllowed,
            $this->idp->alg_none(),
            fn ($response) => $response,
            '🛑 an HMAC signature means the verification key can mint',
            message: 'the signature declares an algorithm DocUp does not accept',
        );
    }

    /**
     * 🛑 An RSA-SHA1 SignatureMethod is refused, whatever else the document
     * gets right (RM-765, B63-4). The allow-list test only walks whatever the
     * list holds, so adding rsa-sha1 to it would have passed the suite.
     */
    public function test_an_rsa_sha1_signature_is_refused(): void
    {
        $this->assertNotContains(XMLSecurityKey::RSA_SHA1, SignatureVerifier::SIGNATURE_ALGORITHMS);

        $this->assertRefusal(
            SamlRejection::AlgorithmNotAllowed,
            (new HostileSamlResponses(XMLSecurityKey::RSA_SHA1))->valid(),
            fn ($response) => $response,
            '🛑 an RSA-SHA1 signature is a SHA-1 signature',
            message: 'the signature declares an algorithm DocUp does not accept',
        );
    }

    /**
     * 🛑 A SHA-1 digest is refused even under an allowed signature algorithm.
     *
     * The digest is what the signature actually covers, so checking only
     * `SignatureMethod` is a complete and common miss.
     */
    public function test_a_sha1_digest_is_refused(): void
    {
        $xml = str_replace(
            'http://www.w3.org/2001/04/xmlenc#sha256',
            'http://www.w3.org/2000/09/xmldsig#sha1',
            $this->idp->valid(),
        );

        $this->assertRefusal(
            SamlRejection::AlgorithmNotAllowed,
            $xml,
            fn ($response) => $response,
            '🛑 a signature over a SHA-1 digest is a SHA-1 signature',
            message: 'the signature digests with an algorithm DocUp does not accept',
        );
    }

    /** A signature made with another key does not verify. */
    public function test_a_signature_from_another_key_is_refused(): void
    {
        $other = new HostileSamlResponses;

        $this->assertRefusal(
            SamlRejection::SignatureInvalid,
            $this->idp->valid(),
            fn ($response) => $response,
            'the certificate decides, and this is the wrong one',
            certificate: $other->certificate(),
            message: 'the signature on <Response> does not verify',
        );
    }

    /**
     * 🛑 Tampering after signing is caught by the digest.
     *
     * The ordinary case the whole mechanism exists for, asserted so that a
     * change which accidentally stopped comparing digests would fail here.
     */
    public function test_a_tampered_value_is_refused(): void
    {
        $xml = str_replace(
            '>'.HostileSamlResponses::SUBJECT.'<',
            '>attacker@evil.test<',
            $this->idp->valid(),
        );

        $this->assertRefusal(
            SamlRejection::SignatureInvalid,
            $xml,
            fn ($response) => $response,
            'a value changed after signing must not verify',
            message: 'the signed digest does not match <Response>',
        );
    }

    // ------------------------------------ the shape of the signature itself

    /**
     * 🛑 A signature carries exactly one reference.
     *
     * A second reference is a second thing signed, and only one of them is the
     * element whose claims are read, so a decoy could ride along with a
     * genuine reference. The algorithms are checked before the cryptography,
     * so the extra reference is refused as itself rather than as a digest that
     * fails.
     */
    public function test_a_signature_carrying_two_references_is_refused(): void
    {
        $xml = $this->tampered($this->idp->valid(), static function (\DOMXPath $xpath): void {
            $reference = self::node($xpath, '/samlp:Response/ds:Signature/ds:SignedInfo/ds:Reference');

            $reference->parentNode?->appendChild($reference->cloneNode(true));
        });

        $this->assertRefusal(
            SamlRejection::SignatureWrapped,
            $xml,
            fn ($response) => $response,
            '🛑 §8.12.18: one reference, to the element itself',
            message: 'the signature carries 2 references; exactly one is required',
        );
    }

    /** A signature that names no algorithm names none of the allowed ones. */
    public function test_a_signature_naming_no_algorithm_is_refused(): void
    {
        $xml = $this->tampered($this->idp->valid(), static function (\DOMXPath $xpath): void {
            self::remove($xpath, '/samlp:Response/ds:Signature/ds:SignedInfo/ds:SignatureMethod');
        });

        $this->assertRefusal(
            SamlRejection::AlgorithmNotAllowed,
            $xml,
            fn ($response) => $response,
            'an absent algorithm is not an allowed one',
            message: 'the signature declares an algorithm DocUp does not accept',
        );
    }

    /** And a reference that names no digest algorithm, likewise. */
    public function test_a_reference_naming_no_digest_algorithm_is_refused(): void
    {
        $xml = $this->tampered($this->idp->valid(), static function (\DOMXPath $xpath): void {
            self::remove($xpath, '/samlp:Response/ds:Signature/ds:SignedInfo/ds:Reference/ds:DigestMethod');
        });

        $this->assertRefusal(
            SamlRejection::AlgorithmNotAllowed,
            $xml,
            fn ($response) => $response,
            'an absent digest algorithm is not an allowed one',
            message: 'the signature digests with an algorithm DocUp does not accept',
        );
    }

    /**
     * 🛑 An element with no `ID` has nothing a signature could reference.
     *
     * Refused as malformed, before the reference is compared: compared, `#`
     * against the reference would read as wrapping, which it is not.
     */
    public function test_an_element_without_an_id_is_refused(): void
    {
        $xml = $this->tampered($this->idp->valid(), static function (\DOMXPath $xpath): void {
            self::node($xpath, '/samlp:Response')->removeAttribute('ID');
        });

        $this->assertRefusal(
            SamlRejection::ResponseMalformed,
            $xml,
            fn ($response) => $response,
            'no id, no enveloped signature',
            message: '<Response> carries no ID for a signature to reference',
        );
    }

    /**
     * 🛑 The signature verified is the element's own, even when another one
     * comes first.
     *
     * The Response's signature is moved after its Assertion, so the first
     * `Signature` anywhere below the Response is the Assertion's. A verifier
     * that took the first one it found would verify the Assertion's signature
     * and call the Response signed.
     */
    public function test_another_signature_first_below_the_element_is_refused(): void
    {
        $xml = $this->tampered($this->idp->valid(), static function (\DOMXPath $xpath): void {
            self::node($xpath, '/samlp:Response')->appendChild(self::node($xpath, '/samlp:Response/ds:Signature'));
        });

        $this->assertRefusal(
            SamlRejection::SignatureWrapped,
            $xml,
            fn ($response) => $response,
            '🛑 the signature inspected and the signature verified are one signature',
            message: 'the first signature below <Response> is not its own',
        );
    }

    /**
     * 🛑 XSW with the genuine id, refused as wrapping.
     *
     * The forgery carries the genuine assertion's id and a copy of its
     * signature, so its reference names it. Resolving that id to the first
     * element carrying it would verify the digest and the signature over the
     * genuine assertion hidden in `<Extensions>`, and admit
     * `attacker@evil.test`. An id that names two elements is refused before
     * either is verified, and as the wrapping it is, not as a failed digest.
     */
    public function test_a_forgery_carrying_the_genuine_id_and_signature_is_refused(): void
    {
        $document = SafeXml::parse($this->idp->signature_wrapping_same_id());
        $response = $document->documentElement;

        $this->assertNotNull($response);

        $read = SafeXml::child($response, HostileSamlResponses::ASSERTION, 'Assertion');

        $this->assertNotNull($read);
        $this->assertSame('assertion-1', $read->getAttribute('ID'), 'the forgery should carry the genuine id');
        $this->assertStringContainsString('evil.test', $read->textContent, 'the forgery should name the attacker');

        try {
            $this->verifier->assertCovers($read, $this->idp->certificate());
            $this->fail('🛑 a forgery carrying the genuine id and signature was accepted');
        } catch (SamlRefused $refused) {
            $this->assertSame(SamlRejection::SignatureWrapped, $refused->rejection);
            $this->assertSame('the signature\'s reference names 2 elements', $refused->getMessage());
        }
    }

    /**
     * And an `Id`, which xmlseclibs resolves as readily as an `ID`, counts as
     * a second element carrying the referenced id.
     */
    public function test_an_id_carried_twice_in_either_spelling_is_refused(): void
    {
        $xml = $this->tampered($this->idp->valid(), static function (\DOMXPath $xpath): void {
            $response = self::node($xpath, '/samlp:Response');
            $decoy = $response->ownerDocument?->createElementNS(HostileSamlResponses::PROTOCOL, 'samlp:Extensions');

            if (! $decoy instanceof \DOMElement) {
                throw new \RuntimeException('the fixture did not parse');
            }

            $decoy->setAttribute('Id', 'response-1');
            $response->appendChild($decoy);
        });

        $this->assertRefusal(
            SamlRejection::SignatureWrapped,
            $xml,
            fn ($response) => $response,
            '🛑 an id is the element it names only while it names one',
            message: 'the signature\'s reference names 2 elements',
        );
    }

    /**
     * 🛑 The identity check, which stands if the library ever resolves a
     * reference to a node other than the element.
     *
     * No document reaches it today: the reference must name the element's own
     * id, the id must name one element, and xmlseclibs 4 refuses a reference
     * that resolves to several. So the library is stood in for, reporting a
     * validated node the way a regressed one might, and the check is called
     * directly. It must refuse any node that is not the element whose claims
     * are read, and no node, and two.
     */
    public function test_a_validated_node_that_is_not_the_element_is_refused(): void
    {
        $document = SafeXml::parse($this->idp->valid());
        $response = $document->documentElement;

        $this->assertNotNull($response);

        $assertion = SafeXml::child($response, HostileSamlResponses::ASSERTION, 'Assertion');

        $this->assertNotNull($assertion);

        $check = new \ReflectionMethod(SignatureVerifier::class, 'assertValidatedNodeIs');

        $cases = [
            'another element' => [['response-1' => $assertion], 'another <Assertion>'],
            'no node' => [null, 'no single element'],
            'two nodes' => [['response-1' => $response, 'assertion-1' => $assertion], 'no single element'],
        ];

        foreach ($cases as $case => [$reported, $covers]) {
            try {
                $check->invoke($this->verifier, self::libraryReporting($reported), $response);
                $this->fail("🛑 {$case} was accepted as the signed element");
            } catch (SamlRefused $refused) {
                $this->assertSame(SamlRejection::SignatureWrapped, $refused->rejection, $case);
                $this->assertSame(
                    "the signature covers {$covers}, not the <Response> whose claims would be read",
                    $refused->getMessage(),
                    $case,
                );
            }
        }

        /* And the element itself, reported alone, passes. */
        $check->invoke($this->verifier, self::libraryReporting(['response-1' => $response]), $response);
    }

    /** A signature with no value does not verify. xmlseclibs throws; DocUp refuses. */
    public function test_a_signature_without_its_value_does_not_verify(): void
    {
        $xml = $this->tampered($this->idp->valid(), static function (\DOMXPath $xpath): void {
            self::remove($xpath, '/samlp:Response/ds:Signature/ds:SignatureValue');
        });

        $this->assertRefusal(
            SamlRejection::SignatureInvalid,
            $xml,
            fn ($response) => $response,
            'no value is not a valid signature',
            message: 'the signature on <Response> does not verify',
        );
    }

    /**
     * The binding's key must come as an X.509 certificate.
     *
     * The same key as a bare public key would verify these signatures, so the
     * refusal can only come from reading it as a certificate, which is what
     * the binding stores and what its fingerprint is taken over.
     */
    public function test_a_bare_public_key_is_not_a_certificate(): void
    {
        $key = openssl_pkey_get_public($this->idp->certificate());

        $this->assertNotFalse($key);

        $details = openssl_pkey_get_details($key);

        $this->assertIsArray($details);
        $this->assertIsString($details['key']);

        $this->assertRefusal(
            SamlRejection::ConfigInvalid,
            $this->idp->valid(),
            fn ($response) => $response,
            'a key is not a certificate',
            certificate: $details['key'],
            message: 'the binding\'s certificate is not a usable X.509 certificate',
        );
    }

    // ---------------------------------------------------------- fixtures

    /**
     * @param  callable(\DOMElement): \DOMElement  $pick  the element to verify
     */
    /**
     * @param  string|null  $message  the refusal's exact text, which is what the
     *                                audit log records and an operator reads
     */
    private function assertRefusal(
        SamlRejection $expected,
        string $xml,
        callable $pick,
        string $because,
        ?string $certificate = null,
        ?string $message = null,
    ): void {
        $document = SafeXml::parse($xml);
        $response = $document->documentElement;

        $this->assertNotNull($response);

        try {
            $this->verifier->assertCovers($pick($response), $certificate ?? $this->idp->certificate());
            $this->fail($because.' — but it verified');
        } catch (SamlRefused $refused) {
            $this->assertSame($expected, $refused->rejection, $because);

            if ($message !== null) {
                $this->assertSame($message, $refused->getMessage(), $because);
            }
        }
    }

    /**
     * `$xml` after `$change`, which gets the document and an XPath with the
     * `samlp`, `saml` and `ds` prefixes bound. For changes made after signing.
     *
     * @param  callable(\DOMXPath): void  $change
     */
    private function tampered(string $xml, callable $change): string
    {
        $document = new \DOMDocument;
        $document->loadXML($xml);

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('samlp', HostileSamlResponses::PROTOCOL);
        $xpath->registerNamespace('saml', HostileSamlResponses::ASSERTION);
        $xpath->registerNamespace('ds', SignatureVerifier::DSIG);

        $change($xpath);

        return (string) $document->saveXML();
    }

    /** The first element `$query` names. A fixture without one fails the test. */
    private static function node(\DOMXPath $xpath, string $query): \DOMElement
    {
        $nodes = $xpath->query($query);
        $node = $nodes === false ? null : $nodes->item(0);

        if (! $node instanceof \DOMElement) {
            throw new \RuntimeException("the fixture has no {$query}");
        }

        return $node;
    }

    /**
     * xmlseclibs, reporting `$nodes` as the nodes its references validated.
     *
     * @param  array<int|string, \DOMNode>|null  $nodes
     */
    private static function libraryReporting(?array $nodes): XMLSecurityDSig
    {
        return new class($nodes) extends XMLSecurityDSig
        {
            /** @param  array<int|string, \DOMNode>|null  $nodes */
            public function __construct(private readonly ?array $nodes)
            {
                parent::__construct();
            }

            /** @return array<int|string, \DOMNode>|null */
            public function getValidatedNodes()
            {
                return $this->nodes;
            }
        };
    }

    /** Remove the first element `$query` names. */
    private static function remove(\DOMXPath $xpath, string $query): void
    {
        $node = self::node($xpath, $query);

        $node->parentNode?->removeChild($node);
    }
}
