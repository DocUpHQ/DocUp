<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Models\ReaderIdentity;
use App\Readers\ReaderSessions;

/**
 * The reader on whose behalf a client is being authorised (§8.24.8): a
 * reader identity, `(binding_id, subject_hash)`, or a DocUp user through the
 * dashboard's own sign-in, never a dashboard user's roles (§19/60).
 */
final readonly class AuthorizingReader
{
    /**
     * @param  string|null  $bindingId  raw 16 bytes; null for a DocUp user,
     *                                  whose sign-in is the dashboard session
     *                                  rather than a binding row
     * @param  string|null  $subjectHash  raw 32 bytes (§8.12.1); null exactly when $bindingId is
     * @param  string|null  $readerIdentityId  raw 16 bytes, once provisioned
     * @param  string|null  $userId  raw 16 bytes, the DocUp user where there is one
     * @param  int|null  $sessionSeconds  🛑 an external binding's reader-session
     *                                    lifetime, which caps the grant (§8.24.10)
     */
    public function __construct(
        public ?string $bindingId,
        public ?string $subjectHash,
        public ?string $readerIdentityId = null,
        public ?string $userId = null,
        public ?int $sessionSeconds = null,
    ) {}

    /**
     * A reader a binding vouched for: OIDC, SAML or the password page.
     *
     * 🛑 §8.24.10: "for a reader from an external binding, that binding's
     * reader-session lifetime", so an agent never outlives the session its
     * reader would hold on a documentation origin. That lifetime is
     * {@see ReaderSessions::ABSOLUTE_SECONDS} for every binding today.
     */
    public static function identity(ReaderIdentity $identity): self
    {
        return new self(
            bindingId: $identity->binding_id,
            subjectHash: $identity->subject_hash,
            readerIdentityId: $identity->id,
            sessionSeconds: ReaderSessions::ABSOLUTE_SECONDS,
        );
    }

    /**
     * A DocUp user through the dashboard's own sign-in, with its MFA. The
     * grant ends at the organisation's grant lifetime, or when the user
     * leaves the organisation or is erased.
     *
     * @param  string  $userId  raw 16 bytes
     */
    public static function user(string $userId): self
    {
        return new self(bindingId: null, subjectHash: null, userId: $userId);
    }
}
