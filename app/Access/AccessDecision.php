<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Access;

use App\Auth\AccessLevel;

/**
 * The answer {@see EffectiveAccess} returns, and the only thing a caller may
 * act on.
 *
 * 🛑 **A decision carries its own status code.** §8.12.23's rules about 404 and
 * 403 and §8.12.24's about 401 are *part of the decision*, not a presentation
 * choice a controller makes afterwards — because the requirement says so in as
 * many words: "The denial outcome is decided by the request's **authorisation
 * state**, never by its `Accept` or `Sec-Fetch-*` headers; those choose only
 * the *representation* of an already-decided outcome."
 *
 * So the controller asks "what status" and never "should this be a 403", and
 * the one thing a header may change is which body shape carries the already
 * decided status (§8.12.24's problem document versus a redirect).
 */
final class AccessDecision
{
    /**
     * @param  AccessLevel  $required  the strongest level any applicable
     *                                 conjunct demanded (§12.3)
     * @param  AccessLevel  $established  the reader's context, after §12.3's
     *                                    `restricted` elevation
     * @param  PolicyRule|null  $rule  the first-match rule, when one matched
     * @param  AccessLeaf|null  $satisfiedBy  §8.12.25's "satisfied by binding X"
     * @param  bool  $rulePubliclyCacheable  §9.3.2's third input. 🛑 Never true on a
     *                                       denial, and never true unless the
     *                                       satisfying rule said so.
     * @param  bool  $challenge  §8.12.23's two permitted 401 cases
     * @param  PolicyRule|null  $shadowRule  a shadow rule that would have
     *                                       matched — recorded, never enforced
     */
    public function __construct(
        public readonly bool $allowed,
        public readonly AccessReason $reason,
        public readonly int $status,
        public readonly AccessLevel $required,
        public readonly AccessLevel $established,
        public readonly ?PolicyRule $rule = null,
        public readonly ?AccessLeaf $satisfiedBy = null,
        public readonly bool $rulePubliclyCacheable = false,
        public readonly bool $challenge = false,
        public readonly ?PolicyRule $shadowRule = null,
    ) {}

    /**
     * 🛑 Whether a `WWW-Authenticate` header is permitted (§8.12.23).
     *
     * > "In every other case, including an anonymous non-interactive request
     * > for a resource whose existence is private, the response is the
     * > project's `deny_status` with **no** `WWW-Authenticate` header."
     *
     * The header is the disclosure: it tells a crawler that something is there
     * to authenticate *for*. A 404 with a challenge on it is a 404 that answers
     * the question it was supposed to refuse.
     */
    public function mayChallenge(): bool
    {
        return $this->challenge && $this->status === 401;
    }

    /**
     * 🛑 Whether this refusal must read as plain absence (S2-08, §8.2.2,
     * §8.12.23), which is to say carry no decision header at all.
     *
     * True for a 404 refusal of a reader who established nothing beyond the
     * public. §8.12.23 gives that reader a 401 wherever the resource's
     * existence is public and wherever a credential was rejected, so a 404
     * to them has exactly one cause: the resource's existence is private.
     * (§8.1.5's single-origin mode refuses everything with the deny status
     * and is the one exception; concealing there costs nothing.) A
     * response that then says *why* it refused — `deny:project_visibility`
     * on a private project's host, `deny:version_visibility` on a private
     * version's slug — is a response an unknown host or slug never gives,
     * and the difference is the answer to the question the 404 was chosen
     * to refuse.
     *
     * 🛑 **False for an authenticated reader, deliberately and not as a
     * verdict.** `deny_status` applies to them whether the resource's
     * existence is public or private, so a 404 alone cannot say which, and
     * this decision does not know the resource. The caller that does decides:
     * the document proxy conceals every refusal of a resource whose existence
     * is private, for every reader (`DocumentController::refuseAccess()`).
     *
     * The reason is not lost. §20.3's decision log records it for every
     * refusal, and §8.12.25's simulator reproduces it on demand — neither
     * reads it from a response.
     */
    public function concealsExistence(): bool
    {
        return ! $this->allowed && $this->status === 404 && $this->established === AccessLevel::Public;
    }

    /**
     * The decision header's value — §17's "the decision header".
     *
     * 🛑 A **reason code and a rule position**, never a reason in prose and
     * never the reader's identity. It rides on the `X-DocUp-` family §7.4
     * strips from every inbound request, so a reader cannot forge one and
     * nothing downstream can mistake theirs for DocUp's.
     *
     * 🛑 **Not on a refusal that must read as absence** — see
     * {@see self::concealsExistence()}. This note used to argue that a code
     * like `project_visibility` "distinguishes nothing" because it is true of
     * every path on a guarded project. True per path, false per name (S2-08):
     * an unknown host carries no decision at all, so the header's presence
     * alone told anybody which hostnames and version slugs were private. The
     * operator loses nothing by its absence there — no `doctor` probe reads
     * it (§8.12.22's containment check asserts the status only), and the
     * reason is in §20.3's log and in §8.12.25's simulator.
     *
     * Everywhere else — an allow, a challenge, an operator's chosen 403 —
     * the codes are stable identifiers from a fixed vocabulary
     * ({@see AccessReason}) that name which conjunct decided, never what
     * exists.
     *
     * @return string `allow|challenge|deny:<reason>[;rule=<n>][;by=<leaf>]`
     */
    public function header(): string
    {
        $value = ($this->allowed ? 'allow' : ($this->challenge ? 'challenge' : 'deny')).':'.$this->reason->value;

        if ($this->rule !== null) {
            $value .= ';rule='.$this->rule->position;
        }

        if ($this->satisfiedBy !== null) {
            $value .= ';by='.$this->satisfiedBy->value;
        }

        return $value;
    }
}
