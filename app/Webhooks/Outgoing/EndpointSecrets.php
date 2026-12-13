<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks\Outgoing;

use App\Credentials\EnvelopeCipher;
use App\Credentials\SealedSecret;
use App\Credentials\SecretString;
use App\Models\WebhookEndpoint;
use App\Webhooks\IntegrationSecrets;

/**
 * The only place an outgoing-webhook signing secret is created, opened or
 * rotated.
 *
 * 🛑 One class for the reason {@see IntegrationSecrets} is one class: a second
 * unsealing path would be a secret read from somewhere nobody is looking at,
 * and §8.19.4's guarantee is that a body carrying DocUp's signature was
 * written by DocUp.
 *
 * 🛑 **The secret is 32 CSPRNG bytes, hex-encoded** (§9.1.4's shape for an
 * enumerable security value) and is returned to the operator exactly once —
 * at creation and at each rotation — because it has to be pasted into the
 * receiver's own configuration. After that it exists only as ciphertext:
 * §8.19.1's API returns the endpoint and never the secret, and
 * {@see WebhookEndpoint::$hidden} keeps both envelopes out of a serialisation
 * nobody thought about.
 */
final readonly class EndpointSecrets
{
    /**
     * How long a rotated-out secret keeps verifying (§8.19.4).
     *
     * 🛑 Twenty-four hours, and the number is a judgement about humans rather
     * than about cryptography: the overlap exists so an operator can rotate
     * now and update the receiver during their working day. Shorter makes
     * rotation a synchronised operation across two systems; much longer
     * leaves a compromised secret valid for a week, which is the thing the
     * rotation was for.
     */
    public const OVERLAP_HOURS = 24;

    /** @param  EnvelopeCipher  $cipher  seals each secret at rest, and opens it (§9.1.7) */
    public function __construct(private EnvelopeCipher $cipher) {}

    /** The secrets, sealed with the installation's envelope cipher. */
    public static function make(): self
    {
        return new self(EnvelopeCipher::fromConfig());
    }

    /**
     * Mint the first secret for an endpoint that is about to be inserted.
     *
     * **Fills the model and does not save it**, deliberately: the caller is
     * inserting the row, and one insert carrying the envelope is better than
     * an insert followed by an update — the gap between the two is a row with
     * no secret, which is a row {@see OutgoingWebhooks} would try to sign
     * with nothing.
     *
     * @return SecretString the secret, once
     */
    public function mint(WebhookEndpoint $endpoint): SecretString
    {
        [$sealed, $secret] = $this->seal($endpoint);

        $endpoint->forceFill([
            'envelope_version' => $sealed->version,
            'kek_fingerprint' => $sealed->kekFingerprint,
            'wrapped_key' => $sealed->wrappedKey,
            'ciphertext' => $sealed->ciphertext,
        ]);

        return $secret;
    }

    /**
     * Rotate the secret, keeping the old one verifying for the overlap.
     *
     * **Saves**, because a rotation is a write of its own with nothing else
     * to batch it with.
     *
     * 🛑 The previous envelope is overwritten by a second rotation rather
     * than accumulating. Two overlapping old secrets would mean a secret
     * believed to be retired still signing, and §8.19.4's rotation is only
     * worth performing if it ends somewhere.
     *
     * @return SecretString the new secret, once
     */
    public function rotate(WebhookEndpoint $endpoint): SecretString
    {
        [$sealed, $secret] = $this->seal($endpoint);

        $endpoint->forceFill([
            'previous_envelope_version' => $endpoint->envelope_version,
            'previous_kek_fingerprint' => $endpoint->kek_fingerprint,
            'previous_wrapped_key' => $endpoint->wrapped_key,
            'previous_ciphertext' => $endpoint->ciphertext,
            'previous_expires_at' => now()->addHours(self::OVERLAP_HOURS),
            'envelope_version' => $sealed->version,
            'kek_fingerprint' => $sealed->kekFingerprint,
            'wrapped_key' => $sealed->wrappedKey,
            'ciphertext' => $sealed->ciphertext,
            'rotated_at' => now(),
        ])->save();

        return $secret;
    }

    /**
     * Unseal the current secret, for signing.
     *
     * 🛑 **No audit event here**, for the reason {@see IntegrationSecrets::open()}
     * gives at greater length: every delivery attempt opens this envelope, so
     * auditing the open would write one §8.22 chain row per attempt — and a
     * failing endpoint retrying on §8.19.4's backoff would be appending to a
     * hash chain on a schedule nobody asked for. The audit event is written
     * for the endpoint's **lifecycle** instead, by {@see Endpoints}.
     *
     * @throws \RuntimeException when no configured key opens the envelope
     */
    public function open(WebhookEndpoint $endpoint): SecretString
    {
        return $this->unseal($endpoint, new SealedSecret(
            version: $endpoint->envelope_version,
            kekFingerprint: $endpoint->kek_fingerprint,
            wrappedKey: $endpoint->wrapped_key,
            ciphertext: $endpoint->ciphertext,
        ));
    }

    /**
     * The rotated-out secret, while the overlap is open; null otherwise.
     *
     * 🛑 Returns null once `previous_expires_at` has passed even though the
     * ciphertext is still in the row. The window closes by the clock, not by
     * a cleanup job having run — so a sweeper that stops running cannot
     * silently extend it.
     */
    public function openPrevious(WebhookEndpoint $endpoint): ?SecretString
    {
        if (! $endpoint->hasOverlappingSecret()) {
            return null;
        }

        return $this->unseal($endpoint, new SealedSecret(
            version: (int) $endpoint->previous_envelope_version,
            kekFingerprint: (string) $endpoint->previous_kek_fingerprint,
            wrappedKey: (string) $endpoint->previous_wrapped_key,
            ciphertext: (string) $endpoint->previous_ciphertext,
        ));
    }

    /**
     * Clear an expired overlap.
     *
     * Housekeeping rather than enforcement — {@see openPrevious()} already
     * refuses by the clock — so that a compromised secret's ciphertext does
     * not sit in the table indefinitely waiting for an offline attacker with
     * the KEK.
     */
    public function forgetExpiredOverlap(WebhookEndpoint $endpoint): void
    {
        if ($endpoint->previous_ciphertext === null || $endpoint->hasOverlappingSecret()) {
            return;
        }

        $endpoint->forceFill([
            'previous_envelope_version' => null,
            'previous_kek_fingerprint' => null,
            'previous_wrapped_key' => null,
            'previous_ciphertext' => null,
            'previous_expires_at' => null,
        ])->save();
    }

    /** @return array{0: SealedSecret, 1: SecretString} */
    private function seal(WebhookEndpoint $endpoint): array
    {
        $secret = bin2hex(random_bytes(32));

        $sealed = $this->cipher->seal(
            ['secret' => $secret],
            EnvelopeCipher::outgoingWebhookAad($endpoint->id, $endpoint->organisation_id),
        );

        return [$sealed, new SecretString($secret)];
    }

    private function unseal(WebhookEndpoint $endpoint, SealedSecret $sealed): SecretString
    {
        $opened = $this->cipher->open(
            $sealed,
            EnvelopeCipher::outgoingWebhookAad($endpoint->id, $endpoint->organisation_id),
        );

        $secret = $opened['secret'] ?? null;

        if (! $secret instanceof SecretString) {
            throw new \RuntimeException('a webhook endpoint envelope opened without a secret in it');
        }

        return $secret;
    }
}
