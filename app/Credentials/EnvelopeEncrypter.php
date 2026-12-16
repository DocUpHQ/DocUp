<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Credentials;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Encryption\EncryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Laravel's encrypter contract, answered by §9.1.7's envelopes (RM-291).
 *
 * 🛑 A value sealed by Laravel's own encrypter is sealed under `APP_KEY`
 * itself, so changing the key means decrypting the value and encrypting it
 * again. `docup:keys:rotate` does neither, by design, and so it passed these
 * values by: an operator who followed the procedure to its last step, and
 * removed the old key, locked out everyone with two-step sign-in. An envelope
 * is sealed under a data key of its own, and only that key is re-wrapped.
 *
 * Fortify is given this in place of the framework's encrypter. A value sealed
 * before the change still opens, through the framework's own.
 */
final readonly class EnvelopeEncrypter implements Encrypter
{
    /** @param  string  $aad  what is sealed, from one of {@see EnvelopeCipher}'s derivations */
    public function __construct(private string $aad) {}

    /**
     * Seal a string.
     *
     * @param  mixed  $value  🛑 a string only; serialising anything else would
     *                        mean unserialising what a database row says
     * @param  bool  $serialize  ignored, for that reason
     *
     * @throws EncryptException when the value is not a string
     */
    public function encrypt(#[\SensitiveParameter] $value, $serialize = true): string
    {
        if (! is_string($value)) {
            throw new EncryptException('Only a string can be sealed.');
        }

        return SealedText::pack(EnvelopeCipher::fromConfig()->seal(['value' => $value], $this->aad));
    }

    /**
     * Open a sealed string.
     *
     * @param  mixed  $payload
     * @param  bool  $unserialize  how the framework's encrypter sealed a value that is not an envelope
     *
     * @throws DecryptException when no configured key opens it, or it belongs to another record
     */
    public function decrypt($payload, $unserialize = true): string
    {
        $text = is_string($payload) ? $payload : '';
        $sealed = SealedText::unpack($text);

        if ($sealed === null) {
            $value = Crypt::decrypt($text, $unserialize);

            return is_string($value) ? $value : throw new DecryptException('The sealed value is not a string.');
        }

        try {
            $opened = EnvelopeCipher::fromConfig()->open($sealed, $this->aad);
        } catch (\RuntimeException $failure) {
            throw new DecryptException($failure->getMessage(), previous: $failure);
        }

        return ($opened['value'] ?? throw new DecryptException('The envelope holds no value.'))->reveal();
    }

    /**
     * Refused: an envelope's key is its own, and nothing outside the cipher holds it.
     *
     * @throws \LogicException always
     */
    public function getKey(): never
    {
        throw new \LogicException('An envelope is sealed under a key of its own (§9.1.7).');
    }

    /**
     * Refused, as {@see getKey()} is.
     *
     * @throws \LogicException always
     */
    public function getAllKeys(): never
    {
        $this->getKey();
    }

    /**
     * Refused, as {@see getKey()} is.
     *
     * @throws \LogicException always
     */
    public function getPreviousKeys(): never
    {
        $this->getKey();
    }
}
