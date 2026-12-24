<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Exceptions;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\Scope;
use App\Support\Refusal;

/**
 * A token could not be minted (§8.13.6).
 *
 * These are for the person minting, who is authenticated and acting
 * deliberately, so they are specific and say what to do instead.
 *
 * 🛑 None of this is ever shown to a token bearer presenting a credential that
 * failed. A failed authentication gets one generic answer, because
 * distinguishing "expired" from "revoked" from "never existed" tells an
 * attacker which of their stolen tokens is worth more effort — which is why
 * {@see ApiTokens::find()} returns null rather than throwing any of these.
 *
 * 🛑 **A {@see Refusal}, and the type is the whole point.** §8.19.1's API
 * reaches the minter, and the dashboard alone needed only the message.
 * `bootstrap/app.php` maps a
 * `Refusal` to `{"error": "<identifier>"}` with a 422 and everything else to a
 * 500, so the token endpoint would otherwise have answered 500 for twelve
 * refusals this class states perfectly well — and a 500 is the answer a CI
 * script retries.
 *
 * 🛑 **The message does not reach the caller; `userMessage()` does.** The
 * messages below are paragraphs written for an operator reading a log, and the
 * handler publishes the identifier alone unless a refusal deliberately says
 * something short and safe. Where the identifier is not enough to act on — a
 * clamp refuses one capability out of six, a binding has one malformed entry —
 * the detail names it, because a caller told only `token.exceeds_credential`
 * would have to bisect their own request to find out which one.
 */
final class TokenRejected extends \RuntimeException implements Refusal
{
    /**
     * @param  string|null  $detail  the one short, safe sentence a caller gets
     *                               over HTTP, or null for the identifier alone
     */
    public function __construct(
        public readonly TokenRejection $rejection,
        string $message,
        public readonly ?string $detail = null,
    ) {
        parent::__construct($message);
    }

    public function identifier(): string
    {
        return $this->rejection->identifier();
    }

    /** The detail the API may publish, or null. */
    public function userMessage(): ?string
    {
        return $this->detail;
    }

    /** A token that would grant nothing. */
    public static function noCapabilities(): self
    {
        return new self(
            TokenRejection::NoCapabilities,
            'A token must grant at least one capability. One granting nothing is a credential '
            .'that can only ever fail, and it will be debugged as a bug rather than recognised '
            .'as a mistake at mint time.'
        );
    }

    /**
     * 🛑 §8.13.6: no token may hold an installation-scope administrative
     * capability.
     *
     * @param  Capability  $capability  the one the request asked for
     */
    public static function installationAdministrative(Capability $capability): self
    {
        return new self(
            TokenRejection::InstallationAdministrative,
            '🛑 §8.13.6: no token may hold installation-scope administrative capability, and '
            ."[{$capability->value}] is one.\n\n"
            .'Checked at mint rather than at use because such a token is dangerous the moment it '
            .'exists: it only has to leak once. Administrative actions need an interactive '
            .'session with step-up re-authentication (§8.13.5).',
            $capability->value.' is installation-scope administrative and no token may hold it.',
        );
    }

    /**
     * 🛑 §8.13.6: a token may hold only what its minter holds, or minting would
     * be a way to escalate.
     *
     * @param  Capability  $capability  the one the minter does not hold
     */
    public static function exceedsMinter(Capability $capability): self
    {
        return new self(
            TokenRejection::ExceedsMinter,
            "You cannot mint a token holding [{$capability->value}] because you do not hold it "
            ."yourself.\n\nOtherwise minting is an escalation primitive: grant a token more than "
            .'you have, then act as the token.',
            'You do not hold '.$capability->value.' yourself.',
        );
    }

    /**
     * 🛑 §8.19.2: a token may not exceed the **credential** that minted it.
     *
     * The escalation this phase found and did not ship. {@see ApiTokens::mint()}
     * clamps to the minting *user*, which is the right rule in the dashboard
     * where the actor is a person. Over §8.19.1's API the actor is a token, and
     * an operator issuing a deliberately narrow CI credential that happens to
     * carry `token.mint` would have handed it the power to mint everything its
     * human holds — so the narrowing they took the trouble to apply would have
     * bought nothing.
     */
    public static function exceedsCredential(Capability $capability): self
    {
        return new self(
            TokenRejection::ExceedsCredential,
            "This credential cannot mint a token holding [{$capability->value}], because the "
            ."credential does not carry it.\n\nIts holder may well hold it. That is not the "
            .'question: a token acting on its own is bounded by its own capability list, or a '
            .'narrow credential carrying [token.mint] is a broad one with an extra step.',
            'This credential does not carry '.$capability->value.'.',
        );
    }

    /**
     * 🛑 §8.13.6 and §8.19.2: a minted token may not reach further than the
     * credential minting it.
     *
     * Separate from the capability clamp because the capability lists can be
     * identical and only the reach differ: a token scoped to one project,
     * minting an organisation-scoped copy of itself, widens nothing a
     * capability comparison would see.
     */
    public static function exceedsCredentialScope(Scope $credentialScope, Scope $requested): self
    {
        return new self(
            TokenRejection::ExceedsCredentialScope,
            "A credential scoped to [{$credentialScope->value}] cannot mint a token scoped to "
            ."[{$requested->value}].\n\nScope may narrow and never widen. Otherwise the narrowing "
            .'is undone by one call, and a credential issued for one project is an '
            .'organisation-wide credential with an extra step.',
            'Scope may only narrow: this credential is scoped to '.$credentialScope->value.'.',
        );
    }

    /**
     * 🛑 A network binding wider than the credential minting it (RM-497).
     */
    public static function exceedsCredentialNetwork(string $credentialRanges): self
    {
        return new self(
            TokenRejection::ExceedsCredentialNetwork,
            "A credential bound to [{$credentialRanges}] cannot mint a token bound more widely.\n\n"
            .'A network binding may narrow and never widen. Otherwise the binding, which makes a '
            .'stolen credential useless outside its network, is undone by one call. Leave the '
            .'field out to inherit the credential\'s ranges.',
            'Network bindings may only narrow: this credential is bound to '.$credentialRanges.'.',
        );
    }

    /**
     * 🛑 An expiry later than the credential minting it (RM-497).
     */
    public static function exceedsCredentialLifetime(\DateTimeInterface $ceiling): self
    {
        return new self(
            TokenRejection::ExceedsCredentialLifetime,
            'A token minted by this credential may expire no later than it does, on '
            .$ceiling->format('Y-m-d').".\n\nOtherwise revoking the credential, or letting it "
            .'expire, would leave a copy of its powers alive. Leave the field out to take the '
            .'credential\'s own expiry.',
            'The token may expire no later than this credential, on '.$ceiling->format('Y-m-d').'.',
        );
    }

    /**
     * A capability this build does not define.
     *
     * @param  string  $value  as the request named it
     */
    public static function capabilityUnknown(string $value): self
    {
        return new self(
            TokenRejection::CapabilityUnknown,
            '"'.$value.'" is not a capability this build defines. The vocabulary a token may '
            ."hold is published by the token endpoint, filtered by §8.13.6's prohibition, so it "
            .'never has to be guessed.',
            'Not a capability this build defines.',
        );
    }

    /**
     * A scope this build does not define.
     *
     * @param  string  $value  as the request named it
     */
    public static function scopeUnknown(string $value): self
    {
        return new self(
            TokenRejection::ScopeUnknown,
            '"'.$value.'" is not a scope this build defines.',
            'Not a scope this build defines.',
        );
    }

    /**
     * A project or collection scope that names no project or collection. It
     * stored the organisation's id in its place, a token that could do
     * nothing, shown once and refused on every use (RM-805, B19-13).
     */
    public static function scopeIdMissing(Scope $scope): self
    {
        return new self(
            TokenRejection::ScopeIdMissing,
            'A '.$scope->value.' token needs scope_id, naming the '.$scope->value.'.',
            'A '.$scope->value.' token needs scope_id.',
        );
    }

    /** An expiry that has already passed. */
    public static function expiryInThePast(): self
    {
        return new self(TokenRejection::ExpiryInThePast, 'A token cannot expire in the past.');
    }

    /** A lifetime beyond §8.13.6's cap of {@see ApiTokens::MAXIMUM_LIFETIME_DAYS} days. */
    public static function expiryTooFar(): self
    {
        return new self(
            TokenRejection::ExpiryTooFar,
            'Token lifetime is capped at '.ApiTokens::MAXIMUM_LIFETIME_DAYS.' days (§8.13.6). '
            .'Use overlap rotation for continuity rather than a longer life: a credential nobody '
            .'has had to re-examine for a year is one nobody knows the scope of.',
            'Token lifetime is capped at '.ApiTokens::MAXIMUM_LIFETIME_DAYS.' days.',
        );
    }

    /**
     * 🛑 A malformed entry in the CIDR binding.
     *
     * Refused at mint rather than stored, because an unparseable range matches
     * nothing and {@see ApiTokens::find()} fails closed — so the token
     * would be bound to the empty set and every request with it would 401 with
     * the same body as a stolen one. Safe, and undiagnosable.
     */
    public static function cidrInvalid(string $entry): self
    {
        return new self(
            TokenRejection::CidrInvalid,
            '"'.$entry.'" is not an address or a CIDR range.'."\n\n"
            .'A token bound to an unparseable range is bound to nothing, and every request with '
            .'it would be refused with exactly the answer a stolen token gets — so this is '
            .'refused here, while you are still looking at the field.',
            /*
             * The caller's own input, echoed back. Safe for the reason the
             * field is: they typed it one request ago, and the alternative is
             * an operator bisecting a ten-entry list against an identifier.
             */
            'Not an address or a CIDR range.',
        );
    }

    /**
     * More network ranges than a token may be bound to.
     *
     * @param  int  $limit  the most a token may carry
     */
    public static function cidrTooMany(int $limit): self
    {
        return new self(
            TokenRejection::CidrTooMany,
            'A token may be bound to at most '.$limit.' ranges. Every entry is compared on every '
            .'request this token makes; a list longer than that is a network boundary rather than '
            .'a credential binding, and belongs in the proxy.',
            'A token may be bound to at most '.$limit.' ranges.',
        );
    }

    /**
     * 🛑 Only the token's own holder may rotate it.
     *
     * Rotation returns a PLAINTEXT. Rotating somebody else's token would hand
     * the rotator a working credential belonging to another user — an
     * impersonation primitive, and one that would look in the audit chain like
     * the owner acting.
     */
    public static function notYours(): self
    {
        return new self(
            TokenRejection::NotYours,
            'Only the holder of a token may rotate it.'."\n\n"
            .'Rotation returns a new plaintext, so rotating another user\'s token would hand you '
            .'a credential that acts as them. Revoke it instead, which needs no secret.',
        );
    }

    /**
     * 🛑 An expired or revoked token cannot be rotated.
     *
     * Rotation exists to preserve continuity across a change of secret, and
     * there is no continuity to preserve once the old secret has stopped
     * working. Rotating a REVOKED token would be worse than useless: it would
     * resurrect a credential somebody deliberately turned off.
     */
    public static function notRotatable(): self
    {
        return new self(
            TokenRejection::NotRotatable,
            'Only a live token can be rotated.'."\n\n"
            .'Rotation carries a token\'s capabilities onto a new secret while the old one '
            .'finishes its life. A revoked token has no life to finish and was turned off on '
            .'purpose; an expired one has already stopped working. Mint a new token.',
        );
    }

    /**
     * 🛑 A token may be rotated once, so at most two secrets are live.
     *
     * Without this, rotating repeatedly leaves one family with three, four or
     * five working credentials and an operator with no idea how many are out
     * there — which is the state rotation exists to end.
     */
    public static function alreadyRotated(): self
    {
        return new self(
            TokenRejection::AlreadyRotated,
            'That token has already been rotated, and its successor is the live one.'."\n\n"
            .'A family holds at most two working secrets: rotating again would leave three, and '
            .'the point of rotation is to know how many are out there. Revoke this one if the '
            .'overlap is no longer wanted; the successor can be rotated once this one has stopped working.',
        );
    }

    /**
     * 🛑 A successor whose predecessor still works is not rotated.
     *
     * The predecessor's overlap window keeps it live, so rotating the successor
     * would leave three working secrets in one family, which the once-only
     * rule exists to prevent (RM-787, B58-4).
     */
    public static function predecessorLive(): self
    {
        return new self(
            TokenRejection::PredecessorLive,
            'The token this one replaced still works, in its overlap window.'."\n\n"
            .'Rotating now would leave three working secrets in one family. Revoke the old token, '
            .'or wait for its overlap to end, then rotate.',
        );
    }

    /**
     * 🛑 An overlap window may only be SHORTENED.
     *
     * Extending the predecessor's expiry during a rotation is the opposite of
     * rotating: it prolongs the life of the secret being replaced, and it would
     * let a caller reach past §8.13.6's 365-day cap by rotating in a circle.
     */
    public static function overlapExtended(): self
    {
        return new self(
            TokenRejection::OverlapExtended,
            'An overlap window can only end sooner than the old token already would.'."\n\n"
            .'Extending it would prolong the secret you are replacing, and rotating in a circle '
            .'would reach past the '.ApiTokens::MAXIMUM_LIFETIME_DAYS.'-day cap one window at a '
            .'time.',
        );
    }
}
