<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Saml;

use App\Auth\Providers\Saml\AssertionReplayCache;
use App\Auth\Providers\Saml\ResponseValidator;
use App\Auth\Providers\Saml\SafeXml;
use App\Auth\Providers\Saml\SamlRefused;
use App\Auth\Providers\Saml\SamlRejection;
use App\Auth\Providers\Saml\SignatureVerifier;
use App\Http\Controllers\Readers\SamlAcsController;
use Illuminate\Support\Facades\Cache;
use Tests\Support\AbuseCorpus;
use Tests\Support\HostileSamlResponses;
use Tests\TestCase;

/**
 * 🛑 §8.12.18's SAML clause, one test per requirement, and §17's seven named
 * refusals each with its own event.
 *
 * `SignatureVerifierTest` covers the two signature requirements and
 * `SafeXmlTest` covers entity expansion and comment truncation. This file
 * covers the rest: exactly one Assertion, `Destination`, the bearer
 * confirmation's `Recipient`, `Audience`, `NotOnOrAfter`, `InResponseTo`, the
 * ≤120-second skew, the replay cache, the encrypted-assertion refusal, and
 * IdP-initiated being off.
 *
 * 🛑 The accepted case is asserted first, in `setUp`'s shape, because a
 * validator that refused everything would pass every hostile test here.
 *
 * It drives {@see SamlAcsController} through its route and names it here,
 * because `mutation-scope.php` finds a changed class's tests by name
 * (§9.4). Without the name, a change to the controller would not run this
 * file under the mutation gate.
 */
final class ResponseValidatorTest extends TestCase
{
    private HostileSamlResponses $idp;

    private ResponseValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->idp = new HostileSamlResponses;
        $this->validator = new ResponseValidator(new SignatureVerifier, new AssertionReplayCache);
    }

    // ------------------------------------------------- the case that works

    /** A correct response validates, and returns the subject it carries. */
    public function test_a_correct_response_validates(): void
    {
        $claims = $this->validate($this->idp->valid());

        $this->assertSame(HostileSamlResponses::SUBJECT, $claims['subject']);
        $this->assertSame('assertion-1', $claims['id']);
    }

    // --------------------------------------- §8.12.18, requirement by requirement

    /** 🛑 "exactly one Assertion" — two is an ambiguity an attacker chooses. */
    public function test_two_assertions_are_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::AssertionCountWrong,
            $this->idp->two_assertions(),
            '🛑 §8.12.18: exactly one Assertion; two forces a choice',
            message: 'the response carries 2 assertions; exactly one is permitted',
        );
    }

    /** 🛑 `Destination` must be this installation's ACS. */
    public function test_a_wrong_destination_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::DestinationMismatch,
            $this->idp->wrong_destination(),
            '🛑 §8.12.18: a response addressed elsewhere is a replay from elsewhere',
            message: 'the response is addressed to another assertion consumer service',
        );
    }

    /**
     * 🛑 `saml-036`: a bearer confirmation whose `Recipient` names another ACS.
     *
     * §17 Phase 40's exit criterion, by name: "A SAML response whose
     * `Recipient` names another ACS URL is refused". Everything else about the
     * response is right — both signatures genuine, `Destination` DocUp's own —
     * so the refusal can only come from reading `Recipient`.
     */
    public function test_a_recipient_naming_another_acs_is_refused(): void
    {
        $this->assertSame(SamlRejection::SubjectConfirmationInvalid->value, AbuseCorpus::expect('saml-036'));

        $this->assertRefusal(
            SamlRejection::SubjectConfirmationInvalid,
            $this->idp->wrong_recipient(),
            '🛑 SAML Profiles §4.1.4.3: an assertion issued for another endpoint is not for this one',
            message: 'a bearer subject confirmation is addressed to another assertion consumer service',
        );
    }

    /**
     * 🛑 And an absent `Recipient` is refused, not skipped.
     *
     * "Check it if it is there" is the easy weakening, and it turns a missing
     * attribute into an assertion bound to no endpoint at all — so it is a test
     * rather than a comment. Profiles §4.1.4.2 makes the attribute mandatory on
     * a bearer confirmation.
     */
    public function test_a_bearer_confirmation_naming_no_recipient_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::SubjectConfirmationInvalid,
            $this->idp->valid(overrides: ['Recipient' => '']),
            '🛑 SAML Profiles §4.1.4.2: a bearer confirmation must name its recipient',
            message: 'a bearer subject confirmation names no recipient',
        );
    }

    /**
     * 🛑 Every bearer confirmation is checked, not only the first.
     *
     * The first confirmation here is DocUp's in every respect and the second
     * names another endpoint, so a validator reading only the first would
     * accept it. And two confirmations that both name DocUp are accepted: the
     * rule is about the address, not the count.
     */
    public function test_every_bearer_confirmation_must_name_this_acs(): void
    {
        $this->assertRefusal(
            SamlRejection::SubjectConfirmationInvalid,
            $this->idp->valid(overrides: ['AdditionalRecipient' => 'https://evil.test/_/auth/saml/acs']),
            '🛑 SAML Profiles §4.1.4.3: the Recipient in any bearer confirmation must match',
            message: 'a bearer subject confirmation is addressed to another assertion consumer service',
        );

        $claims = $this->validate($this->idp->valid(
            overrides: ['AdditionalRecipient' => HostileSamlResponses::acs()],
            assertionId: 'assertion-two-confirmations',
        ));

        $this->assertSame(HostileSamlResponses::SUBJECT, $claims['subject']);
    }

    /** 🛑 `Audience` must name this service provider. */
    public function test_a_wrong_audience_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::AudienceMismatch,
            $this->idp->wrong_audience(),
            '🛑 §8.12.18: an assertion for another SP is valid and not ours',
            message: 'an audience restriction does not name this service provider',
        );
    }

    /**
     * 🛑 RM-514 (§8.12.1): only a persistent NameID identifies a reader. An
     * e-mail address, a transient value or no format at all is refused.
     */
    public function test_only_a_persistent_name_id_is_accepted(): void
    {
        foreach (['saml-041' => $this->idp->name_id_email(), 'saml-042' => $this->idp->name_id_transient(), 'saml-043' => $this->idp->name_id_unstated()] as $case => $response) {
            $this->assertRefusal(
                SamlRejection::from(AbuseCorpus::expect($case)),
                $response,
                '🛑 §8.12.1: '.$case,
            );
        }
    }

    /** 🛑 An expired `NotOnOrAfter`. */
    public function test_an_expired_assertion_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::ConditionsExpired,
            $this->idp->expired_notonorafter(),
            '🛑 §8.12.18: the validity window is verified',
            message: 'the assertion has expired',
        );
    }

    /**
     * 🛑 `saml-037`: a bearer confirmation must say when it ends (RM-220).
     *
     * SAML Profiles §4.1.4.2 requires `NotOnOrAfter` on a bearer
     * `SubjectConfirmationData`. Without one the confirmation never expires,
     * and the Conditions' window is the only thing left bounding a replay.
     */
    public function test_a_bearer_confirmation_without_an_end_is_refused(): void
    {
        $this->assertSame(SamlRejection::SubjectConfirmationInvalid->value, AbuseCorpus::expect('saml-037'));

        $this->assertRefusal(
            SamlRejection::SubjectConfirmationInvalid,
            $this->idp->bearer_without_notonorafter(),
            '🛑 SAML Profiles §4.1.4.2: a bearer confirmation carries NotOnOrAfter',
        );
    }

    /**
     * 🛑 `saml-038`: every bearer confirmation's window, not the first one's.
     *
     * The first confirmation is current and addressed to DocUp; the second is
     * addressed to DocUp too, so only its expired window is wrong. Accepted
     * before RM-220, because only the first was read.
     */
    public function test_an_expired_second_bearer_confirmation_is_refused(): void
    {
        $this->assertSame(SamlRejection::ConditionsExpired->value, AbuseCorpus::expect('saml-038'));

        $this->assertRefusal(
            SamlRejection::ConditionsExpired,
            $this->idp->second_bearer_expired(),
            '🛑 §8.12.18: every bearer confirmation is inside its window',
        );
    }

    /** 🛑 `saml-039`: a bearer confirmation that starts beyond the skew. */
    public function test_a_bearer_confirmation_not_yet_valid_is_refused(): void
    {
        $this->assertSame(SamlRejection::ConditionsExpired->value, AbuseCorpus::expect('saml-039'));

        $this->assertRefusal(
            SamlRejection::ConditionsExpired,
            $this->idp->bearer_not_yet_valid(),
            '🛑 §8.12.18: ≤120 s skew, at the start of the bearer window too',
        );
    }

    /**
     * 🛑 §8.12.18's "≤120 s skew", asserted at **both** edges.
     *
     * A ceiling only matters if something is on each side of it: 130 seconds
     * must fail and 60 must pass, or the test would hold for any tolerance at
     * all — including infinite.
     */
    public function test_the_skew_ceiling_holds_at_both_edges(): void
    {
        $this->assertRefusal(
            SamlRejection::ConditionsExpired,
            $this->idp->clock_skew_130s(),
            '🛑 §8.12.18: 130 seconds exceeds the 120-second ceiling',
            message: 'the assertion is not yet valid',
        );

        /* And inside the ceiling it is accepted, or the ceiling is infinite. */
        $claims = $this->validate($this->idp->valid(now: time() + 60));

        $this->assertSame(HostileSamlResponses::SUBJECT, $claims['subject']);
    }

    /**
     * 🛑 §8.12.18's issuer check: an assertion from another tenant of the
     * same provider.
     *
     * The response is perfectly signed — by the certificate this binding is
     * configured with — and still refused, which is the whole point. A
     * multi-tenant identity provider signing for several entity ids with one
     * key makes the certificate prove "this provider" and not "this tenant", so
     * the signature alone cannot distinguish tenant A's assertion from tenant
     * B's.
     */
    public function test_a_response_from_another_entity_id_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::IssuerMismatch,
            $this->idp->valid(overrides: ['Issuer' => 'https://idp.example.test/realms/globex']),
            '🛑 §8.12.18: an assertion issued for another entity id is not the one this binding names',
            message: 'the response names an identity provider this binding is not configured for',
        );
    }

    /**
     * 🛑 And the **Assertion's** issuer is checked, not only the Response's.
     *
     * The two elements are separately signed and therefore separately
     * forgeable, so a Response naming the configured provider may carry an
     * Assertion naming another — and the claims come from the Assertion. This
     * is the same argument that makes §8.12.18's signature requirement read
     * "Response **and** Assertion", applied to the issuer.
     */
    public function test_an_assertion_from_another_entity_id_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::IssuerMismatch,
            $this->idp->valid(overrides: ['AssertionIssuer' => 'https://idp.example.test/realms/globex']),
            '🛑 §8.12.18: the claims come from the Assertion, so its issuer is the one that counts',
            message: 'the assertion names an identity provider this binding is not configured for',
        );
    }

    /**
     * 🛑 §8.12.18's "IdP-initiated off by default", which is the same fact as a
     * missing `InResponseTo`.
     */
    public function test_an_idp_initiated_response_is_refused(): void
    {
        $document = $this->idp->idp_initiated();

        try {
            $this->validator->validate(
                xml: $document,
                certificate: $this->idp->certificate(),
                issuer: HostileSamlResponses::ISSUER,
                audience: HostileSamlResponses::audience(),
                destination: HostileSamlResponses::acs(),
                /* No request was sent, which is what IdP-initiated means. */
                inResponseTo: null,
            );
            $this->fail('an IdP-initiated response was accepted');
        } catch (SamlRefused $refused) {
            $this->assertSame(SamlRejection::InResponseToUnknown, $refused->rejection);
            $this->assertSame('the response is IdP-initiated, which §8.12.18 refuses by default', $refused->getMessage());
        }
    }

    /** And an `InResponseTo` naming a request DocUp did not send. */
    public function test_an_unknown_in_response_to_is_refused(): void
    {
        try {
            $this->validator->validate(
                xml: $this->idp->valid(),
                certificate: $this->idp->certificate(),
                issuer: HostileSamlResponses::ISSUER,
                audience: HostileSamlResponses::audience(),
                destination: HostileSamlResponses::acs(),
                inResponseTo: 'some-other-request',
            );
            $this->fail('a response to another request was accepted');
        } catch (SamlRefused $refused) {
            $this->assertSame(SamlRejection::InResponseToUnknown, $refused->rejection);
            $this->assertSame('the response answers a different request', $refused->getMessage());
        }
    }

    /**
     * 🛑 RM-221: a refusal names the mismatch, never the provider's value.
     *
     * The detail reaches the audit chain and the logs, and both values are
     * written by whoever sent the response, so echoing them would let a
     * sender put its own text there.
     */
    public function test_a_refusal_never_echoes_the_value_the_response_carried(): void
    {
        try {
            $this->validate($this->idp->wrong_destination());
            $this->fail('a response addressed elsewhere was accepted');
        } catch (SamlRefused $refused) {
            $this->assertSame(SamlRejection::DestinationMismatch, $refused->rejection);
            $this->assertSame('the response is addressed to another assertion consumer service', $refused->getMessage());
            $this->assertStringNotContainsString('evil.test', $refused->getMessage());
        }

        try {
            $this->validator->validate(
                xml: $this->idp->valid('ATTACKER-CHOSEN-REQUEST-ID'),
                certificate: $this->idp->certificate(),
                issuer: HostileSamlResponses::ISSUER,
                audience: HostileSamlResponses::audience(),
                destination: HostileSamlResponses::acs(),
                inResponseTo: 'docup-request-1',
            );
            $this->fail('a response to another request was accepted');
        } catch (SamlRefused $refused) {
            $this->assertSame(SamlRejection::InResponseToUnknown, $refused->rejection);
            $this->assertSame('the response answers a different request', $refused->getMessage());
            $this->assertStringNotContainsString('ATTACKER', $refused->getMessage());
        }
    }

    /** 🛑 "encrypted-assertion-without-signature rejected". */
    public function test_an_encrypted_assertion_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::EncryptedWithoutSignature,
            $this->idp->encrypted_unsigned(),
            '🛑 §8.12.18: encryption is not authentication',
            message: 'an encrypted assertion cannot carry a signature DocUp can check before decrypting it',
        );
    }

    /** An identity provider that refused says so, and DocUp does not guess. */
    public function test_a_failed_status_is_refused(): void
    {
        $xml = str_replace(
            'urn:oasis:names:tc:SAML:2.0:status:Success',
            'urn:oasis:names:tc:SAML:2.0:status:Requester',
            $this->idp->valid(),
        );

        /*
         * 🛑 The status is checked **before** the signatures, so a provider's
         * own refusal does not present as a signature failure — changing the
         * status breaks the signature, and reporting that would send an
         * operator looking for an attack instead of a misconfiguration.
         */
        $this->assertRefusal(
            SamlRejection::StatusNotSuccess,
            $xml,
            '🛑 a provider refusal is its own event, not a signature failure',
            message: 'the identity provider refused with status `urn:oasis:names:tc:SAML:2.0:status:Requester`',
        );
    }

    // ------------------------------------- §8.12.18's replay cache

    /**
     * 🛑 "assertion-id replay cache": the same assertion twice is refused.
     *
     * The first presentation must succeed, which is what makes this a replay
     * test rather than a rejection test.
     */
    public function test_a_replayed_assertion_is_refused(): void
    {
        $xml = $this->idp->replayed_assertion_id();

        $first = $this->validate($xml);

        $this->assertSame('assertion-replayed', $first['id']);

        $this->assertRefusal(
            SamlRejection::AssertionReplayed,
            $xml,
            '🛑 §8.12.18: an assertion travels through the browser, so one use is all it gets',
            message: 'this assertion has already been presented',
        );
    }

    /**
     * 🛑 And a response refused for any **other** reason does not consume the
     * id.
     *
     * The ordering requirement, asserted directly: the replay cache is written
     * last, so an attacker cannot burn a legitimate assertion's id by sending a
     * broken response that happens to carry it. Without this, a refusal would
     * be a denial of service against the reader it was aimed at.
     */
    public function test_a_refused_response_does_not_consume_the_assertion_id(): void
    {
        $audience = HostileSamlResponses::audience();

        /* Refused on the audience, which is checked before the cache is written. */
        try {
            $this->validator->validate(
                xml: $this->idp->valid(assertionId: 'assertion-precious'),
                certificate: $this->idp->certificate(),
                issuer: HostileSamlResponses::ISSUER,
                audience: 'https://somebody-else.example.test/saml/metadata',
                destination: HostileSamlResponses::acs(),
                inResponseTo: 'docup-request-1',
            );
            $this->fail('a wrong audience was accepted');
        } catch (SamlRefused $refused) {
            $this->assertSame(SamlRejection::AudienceMismatch, $refused->rejection);
        }

        /*
         * 🛑 And the id is still fresh, so the reader's real login works. A
         * validator that wrote the cache before checking the audience would
         * fail here — with a replay refusal for an assertion never accepted.
         */
        $claims = $this->validate($this->idp->valid(assertionId: 'assertion-precious'));

        $this->assertSame('assertion-precious', $claims['id']);
        $this->assertSame($audience, HostileSamlResponses::audience());
    }

    /**
     * 🛑 Two identity providers may legitimately issue the same assertion id.
     *
     * Ids are unique only within an issuer, so a cache keyed on the id alone
     * would let one provider's traffic refuse another's — a cross-tenant denial
     * of service through a namespace collision.
     */
    public function test_two_providers_may_use_the_same_assertion_id(): void
    {
        $other = new HostileSamlResponses;

        $this->validate($this->idp->valid(assertionId: 'shared-id'));

        $claims = $this->validator->validate(
            xml: $other->valid(assertionId: 'shared-id'),
            certificate: $other->certificate(),
            issuer: HostileSamlResponses::ISSUER,
            audience: HostileSamlResponses::audience(),
            destination: HostileSamlResponses::acs(),
            inResponseTo: 'docup-request-1',
        );

        $this->assertSame('shared-id', $claims['id']);
    }

    // ------------------------------------------- each check, at its edges

    /**
     * The window is judged at the time the caller gives, not the time the
     * validator reads for itself.
     *
     * The ACS passes one clock so that one request is judged at one instant.
     * A response issued an hour ago was valid an hour ago, and has expired now.
     */
    public function test_the_window_is_judged_at_the_time_it_is_given(): void
    {
        $then = time() - 3600;

        $claims = $this->validate($this->idp->valid(now: $then), now: $then);

        $this->assertSame(HostileSamlResponses::SUBJECT, $claims['subject']);

        $this->assertRefusal(
            SamlRejection::ConditionsExpired,
            $this->idp->valid(now: $then, assertionId: 'assertion-an-hour-old'),
            'an hour-old assertion has expired now',
            message: 'the assertion has expired',
        );
    }

    /** 🛑 A binding with no certificate is refused before the document is read. */
    public function test_a_binding_without_a_certificate_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::ConfigInvalid,
            $this->idp->valid(),
            '🛑 §8.12.18: there is nothing to verify a signature against',
            message: 'the binding has no signing certificate',
            certificate: '',
        );
    }

    /** And a binding that names no identity provider, which no issuer could match. */
    public function test_a_binding_without_an_issuer_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::ConfigInvalid,
            $this->idp->valid(),
            'a binding must name the provider it trusts',
            message: 'the binding names no identity provider',
            issuer: '',
        );
    }

    /** A document that is not a SAML Response, by name or by namespace, is refused. */
    public function test_a_document_that_is_not_a_saml_response_is_refused(): void
    {
        $documents = [
            'another protocol message' => '<samlp:LogoutResponse xmlns:samlp="'.HostileSamlResponses::PROTOCOL.'" ID="logout-1"/>',
            'a Response in another namespace' => '<Response xmlns="urn:example:not-saml" ID="response-1"/>',
        ];

        foreach ($documents as $case => $xml) {
            $this->assertRefusal(
                SamlRejection::ResponseMalformed,
                $xml,
                $case,
                message: 'the document is not a SAML Response',
            );
        }
    }

    /**
     * 🛑 §8.12.18's "Response **and** Assertion", from the other side: a
     * properly signed Assertion inside an unsigned Response is refused.
     *
     * Without the Response's signature, its `Destination`, `InResponseTo` and
     * issuer would be read unsigned.
     */
    public function test_a_signed_assertion_in_an_unsigned_response_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::SignatureMissing,
            $this->idp->reshaped(static function (): void {}, signResponse: false),
            '🛑 §8.12.18: the Response is signed as well as the Assertion',
            message: 'no enveloped signature on <Response>',
        );
    }

    /**
     * 🛑 The Response's issuer is checked on its own, even when the
     * Assertion's matches.
     */
    public function test_the_response_issuer_is_checked_on_its_own(): void
    {
        $this->assertRefusal(
            SamlRejection::IssuerMismatch,
            $this->idp->valid(overrides: [
                'Issuer' => 'https://idp.example.test/realms/globex',
                'AssertionIssuer' => HostileSamlResponses::ISSUER,
            ]),
            '🛑 §8.12.18: the Response names its issuer as well',
            message: 'the response names an identity provider this binding is not configured for',
        );
    }

    /** A refusing status is named in the refusal, and a missing one is called absent. */
    public function test_a_status_is_named_in_its_refusal(): void
    {
        $this->assertRefusal(
            SamlRejection::StatusNotSuccess,
            $this->idp->valid(overrides: ['StatusCode' => 'urn:oasis:names:tc:SAML:2.0:status:Responder']),
            'the provider says why it refused',
            message: 'the identity provider refused with status `urn:oasis:names:tc:SAML:2.0:status:Responder`',
        );

        $this->assertRefusal(
            SamlRejection::StatusNotSuccess,
            $this->reshaped(static function (\DOMDocument $document, \DOMElement $response): void {
                $response->removeChild(self::child($response, 'Status', HostileSamlResponses::PROTOCOL));
            }),
            'a response without a status has not succeeded',
            message: 'the identity provider refused with status another status',
        );
    }

    /** No assertion at all is a count other than one, and is named. */
    public function test_a_response_without_an_assertion_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::AssertionCountWrong,
            $this->reshaped(static function (\DOMDocument $document, \DOMElement $response, \DOMElement $assertion): void {
                $response->removeChild($assertion);
            }, signAssertion: false),
            'a response with no assertion asserts nothing',
            message: 'the response carries 0 assertions; exactly one is permitted',
        );
    }

    /**
     * 🛑 A missing `Destination` matches no binding, not even one whose own
     * destination is empty.
     */
    public function test_a_missing_destination_matches_nothing(): void
    {
        $this->assertRefusal(
            SamlRejection::DestinationMismatch,
            $this->idp->valid(overrides: ['Destination' => '']),
            '🛑 §8.12.18: an unaddressed response is not addressed here',
            message: 'the response names no destination',
        );

        $this->assertRefusal(
            SamlRejection::DestinationMismatch,
            $this->idp->valid(overrides: ['Destination' => '']),
            '🛑 empty is unset on both sides, and unset never matches',
            message: 'the response names no destination',
            destination: '',
        );
    }

    /** 🛑 `InResponseTo`, in each of its refusals: the mismatch named, the value never (RM-221). */
    public function test_in_response_to_is_named_in_each_refusal(): void
    {
        $this->assertRefusal(
            SamlRejection::InResponseToUnknown,
            $this->idp->valid(),
            'an answer to a request when none is awaited',
            message: 'the response answers a request DocUp has no record of',
            inResponseTo: null,
        );

        $this->assertRefusal(
            SamlRejection::InResponseToUnknown,
            $this->idp->idp_initiated(),
            'no answer when a request is awaited',
            message: 'the response answers no request',
        );

        $this->assertRefusal(
            SamlRejection::InResponseToUnknown,
            $this->idp->idp_initiated(),
            '🛑 an empty request id is not one an empty answer matches',
            message: 'the response answers no request',
            inResponseTo: '',
        );
    }

    /**
     * 🛑 The bearer confirmation carries its data, is `bearer`, and answers
     * the same request as the Response.
     */
    public function test_the_subject_confirmation_must_answer_this_request(): void
    {
        $this->assertRefusal(
            SamlRejection::SubjectConfirmationInvalid,
            $this->reshaped(static function (\DOMDocument $document, \DOMElement $response, \DOMElement $assertion): void {
                $confirmation = self::child(self::child($assertion, 'Subject'), 'SubjectConfirmation');
                $confirmation->removeChild(self::child($confirmation, 'SubjectConfirmationData'));
            }),
            'a confirmation without its data confirms nothing',
            message: 'the assertion carries no subject confirmation',
        );

        $this->assertRefusal(
            SamlRejection::SubjectConfirmationInvalid,
            $this->reshaped(static function (\DOMDocument $document, \DOMElement $response, \DOMElement $assertion): void {
                self::child(self::child($assertion, 'Subject'), 'SubjectConfirmation')
                    ->setAttribute('Method', 'urn:oasis:names:tc:SAML:2.0:cm:holder-of-key');
            }),
            'Web Browser SSO is bearer',
            message: 'the subject confirmation is not `bearer`',
        );

        $this->assertRefusal(
            SamlRejection::SubjectConfirmationInvalid,
            $this->reshaped(static function (\DOMDocument $document, \DOMElement $response, \DOMElement $assertion): void {
                self::child(self::child(self::child($assertion, 'Subject'), 'SubjectConfirmation'), 'SubjectConfirmationData')
                    ->setAttribute('InResponseTo', 'docup-request-2');
            }),
            '🛑 SAML Profiles §4.1.4.2: the confirmation answers the Response\'s request',
            message: 'the subject confirmation answers a different request',
        );
    }

    /**
     * 🛑 A confirmation of another method is skipped, and the bearer
     * confirmations after it are still checked.
     *
     * A validator that stopped at the first confirmation it does not handle
     * would never read the bearer confirmation after it, which names another
     * endpoint. And a bearer confirmation without its data names no recipient.
     */
    public function test_confirmations_after_one_of_another_method_are_checked(): void
    {
        $this->assertRefusal(
            SamlRejection::SubjectConfirmationInvalid,
            $this->reshaped(static function (\DOMDocument $document, \DOMElement $response, \DOMElement $assertion): void {
                $subject = self::child($assertion, 'Subject');

                $other = self::element($document, 'SubjectConfirmation');
                $other->setAttribute('Method', 'urn:oasis:names:tc:SAML:2.0:cm:holder-of-key');
                $subject->appendChild($other);

                $data = self::element($document, 'SubjectConfirmationData');
                $data->setAttribute('Recipient', 'https://evil.test/_/auth/saml/acs');

                $elsewhere = self::element($document, 'SubjectConfirmation');
                $elsewhere->setAttribute('Method', 'urn:oasis:names:tc:SAML:2.0:cm:bearer');
                $elsewhere->appendChild($data);
                $subject->appendChild($elsewhere);
            }),
            '🛑 SAML Profiles §4.1.4.3: every bearer confirmation names this ACS',
            message: 'a bearer subject confirmation is addressed to another assertion consumer service',
        );

        $this->assertRefusal(
            SamlRejection::SubjectConfirmationInvalid,
            $this->reshaped(static function (\DOMDocument $document, \DOMElement $response, \DOMElement $assertion): void {
                $bare = self::element($document, 'SubjectConfirmation');
                $bare->setAttribute('Method', 'urn:oasis:names:tc:SAML:2.0:cm:bearer');

                self::child($assertion, 'Subject')->appendChild($bare);
            }),
            '🛑 SAML Profiles §4.1.4.2: a bearer confirmation names its recipient',
            message: 'a bearer subject confirmation names no recipient',
        );
    }

    /**
     * 🛑 The validity window, at each of its edges.
     *
     * Issued at `$at`, the assertion is valid from 30 seconds before until 300
     * seconds after, and §8.12.18 allows 120 seconds of skew either way: valid
     * from `$at - 150` up to, not including, `$at + 420`.
     */
    public function test_the_window_holds_at_each_edge(): void
    {
        $at = time();

        foreach ([-150, 200, 419] as $offset) {
            $claims = $this->validate($this->idp->valid(now: $at, assertionId: "edge{$offset}"), now: $at + $offset);

            $this->assertSame(HostileSamlResponses::SUBJECT, $claims['subject'], "valid at {$offset}s");
        }

        $this->assertRefusal(
            SamlRejection::ConditionsExpired,
            $this->idp->valid(now: $at, assertionId: 'edge-early'),
            'before the window and its skew',
            message: 'the assertion is not yet valid',
            now: $at - 151,
        );

        $this->assertRefusal(
            SamlRejection::ConditionsExpired,
            $this->idp->valid(now: $at, assertionId: 'edge-late'),
            'at the end of the window and its skew',
            message: 'the assertion has expired',
            now: $at + 420,
        );
    }

    /**
     * 🛑 RM-220: a confirmation of another method is passed over, not taken as
     * the end of the list. A sender-vouches confirmation between two bearer
     * ones, with no window of its own, must neither be refused for lacking one
     * nor stop the check before the second bearer, whose window has closed.
     *
     * The first confirmation stays the bearer one, because
     * assertInResponseTo() requires that of the first.
     */
    public function test_a_non_bearer_confirmation_does_not_end_the_bearer_check(): void
    {
        $at = time();

        $bearerVouchedBearer = fn (string $id, int $secondEnd): string => $this->reshaped(
            static function (\DOMDocument $document, \DOMElement $response, \DOMElement $assertion) use ($id, $at, $secondEnd): void {
                $assertion->setAttribute('ID', $id);

                $subject = self::child($assertion, 'Subject');
                $bearer = self::child($subject, 'SubjectConfirmation');

                $second = $bearer->cloneNode(true);
                assert($second instanceof \DOMElement);
                self::child($second, 'SubjectConfirmationData')
                    ->setAttribute('NotOnOrAfter', gmdate('Y-m-d\TH:i:s\Z', $at + $secondEnd));

                $vouched = $document->createElementNS(HostileSamlResponses::ASSERTION, 'saml:SubjectConfirmation');
                $vouched->setAttribute('Method', 'urn:oasis:names:tc:SAML:2.0:cm:sender-vouches');

                $subject->insertBefore($second, $bearer->nextSibling);
                $subject->insertBefore($vouched, $second);
            },
            now: $at,
        );

        $this->assertSame('vouched-live', $this->validate($bearerVouchedBearer('vouched-live', 300), now: $at)['id']);

        $this->assertRefusal(
            SamlRejection::ConditionsExpired,
            $bearerVouchedBearer('vouched-expired', -400),
            '🛑 the bearer after another method is still checked',
            message: 'a bearer subject confirmation has expired',
            now: $at,
        );
    }

    /**
     * 🛑 The bearer confirmation's own expiry is checked inside the
     * assertion's window, at its edge.
     */
    public function test_an_expired_bearer_confirmation_is_refused_inside_the_window(): void
    {
        $at = time();

        $shortBearer = fn (string $id): string => $this->reshaped(
            static function (\DOMDocument $document, \DOMElement $response, \DOMElement $assertion) use ($id, $at): void {
                $assertion->setAttribute('ID', $id);

                self::child(self::child(self::child($assertion, 'Subject'), 'SubjectConfirmation'), 'SubjectConfirmationData')
                    ->setAttribute('NotOnOrAfter', gmdate('Y-m-d\TH:i:s\Z', $at + 100));
            },
            now: $at,
        );

        $claims = $this->validate($shortBearer('bearer-inside'), now: $at + 219);

        $this->assertSame('bearer-inside', $claims['id']);

        $this->assertRefusal(
            SamlRejection::ConditionsExpired,
            $shortBearer('bearer-expired'),
            '🛑 the bearer confirmation expires on its own clock',
            message: 'a bearer subject confirmation has expired',
            now: $at + 220,
        );
    }

    /**
     * 🛑 An assertion with no expiry is refused: it would be valid forever.
     * One with no start is a window open from the beginning, and is accepted.
     */
    public function test_an_assertion_must_say_when_it_expires(): void
    {
        $this->assertRefusal(
            SamlRejection::ConditionsExpired,
            $this->reshaped(static function (\DOMDocument $document, \DOMElement $response, \DOMElement $assertion): void {
                self::child($assertion, 'Conditions')->removeAttribute('NotOnOrAfter');
            }),
            '🛑 §8.12.18: the window is verified, so there must be one',
            message: 'the assertion has no `NotOnOrAfter`, so it would never expire',
        );

        $claims = $this->validate($this->reshaped(
            static function (\DOMDocument $document, \DOMElement $response, \DOMElement $assertion): void {
                $assertion->setAttribute('ID', 'assertion-no-start');

                self::child($assertion, 'Conditions')->removeAttribute('NotBefore');
            },
        ));

        $this->assertSame('assertion-no-start', $claims['id']);
    }

    /**
     * 🛑 The replay cache keeps an assertion until its own window closes.
     *
     * Valid for 300 seconds after issue plus the skew, an assertion
     * remembered only for 120 seconds after it was presented could be
     * replayed between the cache's 240-second floor and the end of its window.
     */
    public function test_an_assertion_is_remembered_until_its_window_closes(): void
    {
        $at = time();
        $xml = $this->idp->valid(now: $at, assertionId: 'assertion-remembered');

        $this->validate($xml, now: $at);

        $this->travel(300)->seconds();

        $this->assertRefusal(
            SamlRejection::AssertionReplayed,
            $xml,
            '🛑 §8.12.18: within its window, a second presentation is a replay',
            message: 'this assertion has already been presented',
            now: $at + 300,
        );
    }

    /** 🛑 An empty `NameID` is no subject: every such reader would be one account. */
    public function test_an_empty_name_id_is_refused(): void
    {
        $this->assertRefusal(
            SamlRejection::SubjectMissing,
            $this->idp->valid(overrides: ['NameID' => '']),
            '🛑 the subject is the account, so it must name one',
            message: 'the assertion carries an empty NameID',
        );
    }

    /**
     * The attributes come back as the provider sent them, across statements,
     * less what DocUp does not keep: a name or a value that is empty or longer
     * than 255 characters.
     */
    public function test_attributes_are_read_within_their_limits(): void
    {
        $name = str_repeat('n', 255);

        $xml = $this->reshaped(
            static function (\DOMDocument $document, \DOMElement $response, \DOMElement $assertion) use ($name): void {
                /** @param  list<array{string, list<string>}>  $attributes */
                $statement = static function (array $attributes) use ($document, $assertion): void {
                    $statement = self::element($document, 'AttributeStatement');

                    foreach ($attributes as [$attributeName, $values]) {
                        $attribute = self::element($document, 'Attribute');
                        $attribute->setAttribute('Name', $attributeName);

                        foreach ($values as $value) {
                            $element = self::element($document, 'AttributeValue');
                            $element->appendChild($document->createTextNode($value));
                            $attribute->appendChild($element);
                        }

                        $statement->appendChild($attribute);
                    }

                    $assertion->appendChild($statement);
                };

                $statement([
                    ['', ['unnamed']],
                    ['email', ['reader@acme.test']],
                    [$name.'x', ['a name too long']],
                    [$name, ['a name at the limit']],
                    ['groups', ['', 'docs-readers', str_repeat('v', 256), str_repeat('v', 255)]],
                ]);

                $statement([['email', ['second@acme.test']]]);
            },
        );

        $this->assertSame([
            'email' => ['reader@acme.test', 'second@acme.test'],
            $name => ['a name at the limit'],
            'groups' => ['docs-readers', str_repeat('v', 255)],
        ], $this->validate($xml)['attributes']);
    }

    // ---------------------------------------------------------- fixtures

    /**
     * Validate `$xml` as the binding configured here would, at `$now`.
     *
     * @return array{id: string, subject: string, attributes: array<string, list<string>>}
     */
    private function validate(
        string $xml,
        ?int $now = null,
        ?string $certificate = null,
        string $issuer = HostileSamlResponses::ISSUER,
        ?string $destination = null,
        ?string $inResponseTo = 'docup-request-1',
    ): array {
        return $this->validator->validate(
            xml: $xml,
            certificate: $certificate ?? $this->idp->certificate(),
            issuer: $issuer,
            audience: HostileSamlResponses::audience(),
            destination: $destination ?? HostileSamlResponses::acs(),
            inResponseTo: $inResponseTo,
            now: $now,
        );
    }

    /**
     * @param  string|null  $message  the refusal's exact text, which is what the
     *                                audit log records and an operator reads
     */
    private function assertRefusal(
        SamlRejection $expected,
        string $xml,
        string $because,
        ?string $message = null,
        ?int $now = null,
        ?string $certificate = null,
        string $issuer = HostileSamlResponses::ISSUER,
        ?string $destination = null,
        ?string $inResponseTo = 'docup-request-1',
    ): void {
        try {
            $this->validate($xml, $now, $certificate, $issuer, $destination, $inResponseTo);
            $this->fail($because.' — but it validated');
        } catch (SamlRefused $refused) {
            $this->assertSame($expected, $refused->rejection, $because);

            if ($message !== null) {
                $this->assertSame($message, $refused->getMessage(), $because);
            }
        }
    }

    /**
     * A signed response whose Assertion `$change` reshaped first. `$change`
     * gets the document, the Response and the Assertion.
     *
     * @param  callable(\DOMDocument, \DOMElement, \DOMElement): void  $change
     */
    private function reshaped(callable $change, ?int $now = null, bool $signAssertion = true): string
    {
        return $this->idp->reshaped($change, now: $now, signAssertion: $signAssertion);
    }

    /** The first child of `$parent` named `$name`, by default in the SAML assertion namespace. */
    private static function child(
        \DOMElement $parent,
        string $name,
        string $namespace = HostileSamlResponses::ASSERTION,
    ): \DOMElement {
        $child = SafeXml::child($parent, $namespace, $name);

        if ($child === null) {
            throw new \RuntimeException("the fixture has no <{$name}>");
        }

        return $child;
    }

    /** A new element in the SAML assertion namespace. */
    private static function element(\DOMDocument $document, string $name): \DOMElement
    {
        return $document->createElementNS(HostileSamlResponses::ASSERTION, 'saml:'.$name);
    }
}
