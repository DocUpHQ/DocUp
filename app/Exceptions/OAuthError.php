<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Exceptions;

/**
 * An RFC 6749 error from the authorization server (§8.24.10).
 *
 * 🛑 `redirectable` is false until the client and its `redirect_uri` are
 * both proven. RFC 6749 §4.1.2.1 forbids sending the browser to an
 * unverified redirect, so such an error is shown to the reader instead, and
 * an open redirector is not built by accident.
 */
final class OAuthError extends \RuntimeException
{
    /**
     * @param  string  $error  the RFC 6749, RFC 7009 or RFC 8707 error code
     * @param  string  $description  fixed text, never an echo of the request
     * @param  int  $httpStatus  the token endpoint's status for it
     * @param  bool  $redirectable  whether it may go back to the client's redirect_uri
     * @param  string|null  $location  the verified redirect carrying it, once known
     */
    public function __construct(
        public readonly string $error,
        public readonly string $description,
        public readonly int $httpStatus = 400,
        public readonly bool $redirectable = false,
        public readonly ?string $location = null,
    ) {
        parent::__construct($error);
    }

    /** The same error, to be delivered at a redirect the authorization server built. */
    public function at(string $location): self
    {
        return new self($this->error, $this->description, $this->httpStatus, $this->redirectable, $location);
    }

    /** RFC 6749 §5.2's `invalid_request`. */
    public static function invalidRequest(string $description, bool $redirectable = false): self
    {
        return new self('invalid_request', $description, 400, $redirectable);
    }

    /** `invalid_client`: unknown, or failed authentication at the token endpoint. */
    public static function invalidClient(): self
    {
        return new self('invalid_client', 'The client is not known here.', 401);
    }

    /**
     * `invalid_grant`: a code or refresh token that is unknown, used, expired,
     * revoked or bound to something else. One answer for all of them.
     */
    public static function invalidGrant(): self
    {
        return new self('invalid_grant', 'The grant is not valid.', 400);
    }

    /** RFC 8707 §2's `invalid_target`. */
    public static function invalidTarget(bool $redirectable = false): self
    {
        return new self('invalid_target', 'The resource is not an MCP endpoint here.', 400, $redirectable);
    }

    /** `invalid_scope`: anything but `docs:read`. */
    public static function invalidScope(): self
    {
        return new self('invalid_scope', 'The only scope is docs:read.', 400, true);
    }

    /** `unsupported_grant_type` / `unsupported_response_type`. */
    public static function unsupported(string $error): self
    {
        return new self($error, 'Not supported here.', 400, $error === 'unsupported_response_type');
    }

    /**
     * A client known here whose metadata document cannot be fetched again
     * just now (§8.24.11). 503, so it retries rather than starting over.
     */
    public static function temporarilyUnavailable(): self
    {
        return new self('temporarily_unavailable', 'The client could not be checked just now. Try again shortly.', 503);
    }

    /** RFC 6749 §5.2's `unauthorized_client`: a known client the organisation has not approved (§8.24.11). */
    public static function unapprovedClient(): self
    {
        return new self('unauthorized_client', 'An administrator of this organisation has not approved the client.', 400);
    }

    /** §8.24.12: the organisation's identity provider did not answer, so its assertion cannot be checked yet. */
    public static function providerUnavailable(): self
    {
        return new self('temporarily_unavailable', 'The identity provider could not be reached just now. Try again shortly.', 503);
    }

    /** `access_denied`: the reader, or the absence of a way to ask one, said no. */
    public static function accessDenied(string $description): self
    {
        return new self('access_denied', $description, 400, true);
    }
}
