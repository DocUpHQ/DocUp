<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A spent authorization code presented again (RFC 6749 §4.1.2: "If an
 * authorization code is used more than once, the authorization server MUST
 * deny the request and SHOULD revoke … all tokens previously issued based on
 * that authorization code"). The token endpoint answers `invalid_grant`, as
 * for any bad code, and revokes the grant this carries.
 */
final class OAuthCodeReplayed extends \RuntimeException
{
    /** @param  string|null  $grantId  raw 16 bytes, the grant the code became, if it became one */
    public function __construct(public readonly ?string $grantId)
    {
        parent::__construct('invalid_grant');
    }
}
