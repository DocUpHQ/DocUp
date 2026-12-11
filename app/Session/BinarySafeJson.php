<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Session;

/**
 * Keeps binary strings intact through Laravel's JSON session serialization.
 *
 * 🛑 Phase 42, found by the browser sign-in test (RM-21). Laravel encodes a
 * JSON session with `json_encode(..., JSON_INVALID_UTF8_SUBSTITUTE)`, which
 * silently turns every byte that is not UTF-8 into U+FFFD. DocUp's keys are raw
 * 16-byte UUIDv7 (§9.1), and the session guard keeps the signed-in person's key
 * in the session, as Fortify keeps the person at the TOTP challenge
 * (`login.id`). So the request after every successful sign-in found nobody,
 * then failed writing the corrupted, longer id into `sessions.user_id`.
 * Dashboard sign-in had never worked with the database session driver that
 * `.env.example` ships. The HTTP tests use the array driver, which never
 * serialises, so only a real browser could see it.
 *
 * JSON stays. config/session.php records why: with PHP serialization, a leaked
 * APP_KEY is a gadget-chain remote code execution. A string that is not UTF-8
 * is stored as `{"\u0000b64": "<base64>"}` and restored on read. Valid UTF-8
 * passes through untouched, so a session written before this change reads back
 * the same.
 *
 * 🛑 It replaces Illuminate's `Store::save()` and `Store::readFromHandler()`
 * whole. Both are short, and a whole method is easier to audit than hooks in
 * the middle of one. `BinarySessionTest` round-trips binary through the real
 * session service, so a framework change that stops calling these fails there.
 *
 * A binary array KEY is not covered; nothing in DocUp keys a session array by
 * raw bytes, and JSON object keys cannot carry the marker.
 */
trait BinarySafeJson
{
    /** The marker key. A NUL keeps it out of anything a person could type. */
    private const string BINARY = "\0b64";

    /**
     * Save the session data to storage, binary strings included.
     *
     * PHP serialization keeps bytes as they are, so only JSON is handled here.
     */
    public function save(): void
    {
        if ($this->serialization !== 'json') {
            parent::save();

            return;
        }

        $this->ageFlashData();

        $this->prepareErrorBagForSerialization();

        $this->handler->write($this->getId(), $this->prepareForStorage(
            (string) json_encode(self::wrapBinary($this->attributes), JSON_INVALID_UTF8_SUBSTITUTE)
        ));

        $this->started = false;
    }

    /**
     * Read the session data from the handler, restoring binary strings.
     *
     * @return array<mixed>
     */
    protected function readFromHandler()
    {
        if ($this->serialization !== 'json') {
            return parent::readFromHandler();
        }

        $data = $this->handler->read($this->getId());

        if ($data !== '' && $data !== false) {
            $decoded = json_decode($this->prepareForUnserialize($data), true);

            if (is_array($decoded)) {
                return (array) self::unwrapBinary($decoded);
            }
        }

        return [];
    }

    private static function wrapBinary(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_check_encoding($value, 'UTF-8') ? $value : [self::BINARY => base64_encode($value)];
        }

        // array_map() with one array keeps its keys.
        return is_array($value) ? array_map(self::wrapBinary(...), $value) : $value;
    }

    private static function unwrapBinary(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (count($value) === 1 && isset($value[self::BINARY]) && is_string($value[self::BINARY])) {
            $bytes = base64_decode($value[self::BINARY], true);

            return $bytes === false ? $value : $bytes;
        }

        return array_map(self::unwrapBinary(...), $value);
    }
}
