<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\Oidc;

use App\Auth\Providers\RefusalDetail;
use App\Support\Refusal;

/**
 * An OIDC exchange refused, carrying the reason as a stable identifier.
 *
 * 🛑 **The `detail` is for the operator, never for the reader.** It goes to
 * the application log beside the audit event ({@see RefusalDetail}); the
 * chain holds only the identifier (RM-788, B06-9). §8.12.23 makes a failed login the project's `deny_status` with no
 * body, so nothing here reaches a browser — which is what lets the detail be
 * specific enough to be useful. A message that had to be safe to show a
 * stranger would have to say nothing.
 *
 * 🛑 `detail` is also **not** where provider-supplied text goes. §8.22.5 keeps
 * free text out of the audit chain, and an IdP's `error_description` is free
 * text somebody else wrote. Describe what DocUp concluded, not what the
 * provider said.
 */
final class OidcRefused extends \RuntimeException implements Refusal
{
    /**
     * @param  string|null  $organisationId  raw 16 bytes: whose exchange was
     *                                       refused, when the refusal knows
     *                                       before the callback does
     * @param  string|null  $bindingId  raw 16 bytes, likewise
     */
    private function __construct(
        public readonly OidcRejection $rejection,
        string $detail,
        public readonly ?string $organisationId = null,
        public readonly ?string $bindingId = null,
    ) {
        parent::__construct($detail);
    }

    /** A refusal that names only its reason. */
    public static function of(OidcRejection $rejection, string $detail = ''): self
    {
        return new self($rejection, $detail === '' ? $rejection->value : $detail);
    }

    /**
     * A refusal of an exchange DocUp has already identified, carrying whose it
     * was.
     *
     * For a refusal raised before the callback has resolved a binding — a
     * redeemed exchange presented again — so that its audit event lands in the
     * organisation's chain and names the binding, rather than reading
     * "unresolved" about an exchange the stored row identified exactly. Both
     * ids come from DocUp's own row, never from the request.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string  $bindingId  raw 16 bytes
     */
    public static function ofExchange(
        OidcRejection $rejection,
        string $organisationId,
        string $bindingId,
        string $detail = '',
    ): self {
        return new self($rejection, $detail === '' ? $rejection->value : $detail, $organisationId, $bindingId);
    }

    /**
     * §8.19.1's stable identifier: the rejection's own value, already
     * namespaced `area.reason`.
     */
    public function identifier(): string
    {
        return $this->rejection->value;
    }
}
