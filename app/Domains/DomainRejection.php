<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Domains;

/**
 * Why a domain write was refused, as a stable identifier.
 *
 * 🛑 §8.1.11 public contract: these reach the audit log, the dashboard, the
 * API and an operator's tooling, so renaming one breaks something outside
 * this repository.
 *
 * 🛑 **Every value here is a refusal, never a warning**, and §8.10.4 is the
 * reason: "Proof of domain control MUST precede any certificate issuance or
 * any byte served for a custom hostname." A warning is a refusal somebody
 * clicked past, and what is on the other side of this one is serving another
 * organisation's hostname.
 */
enum DomainRejection: string
{
    /** Not a hostname: too long, empty label, illegal character. */
    case HostMalformed = 'domain.host_malformed';

    /**
     * 🛑 §8.10.7: "mixed-script or Unicode-confusable hostnames MUST be
     * rejected."
     *
     * The attack is `аpple.com` with a Cyrillic а — visually identical, a
     * different hostname, and a reader who checks the address bar is
     * reassured by it.
     */
    case HostConfusable = 'domain.host_confusable';

    /** The name is inside the installation's own apexes, which it owns. */
    case HostReserved = 'domain.host_reserved';

    /** 🛑 §8.10.5: another organisation has a **proven** claim on it. */
    case HostClaimed = 'domain.host_claimed';

    /**
     * 🛑 §8.10.4: the hostname sits under an apex another organisation has
     * proven. "No other organisation may bind under it."
     */
    case ParentClaimed = 'domain.parent_claimed';

    /**
     * 🛑 §8.10.9's tombstone: released within the last 90 days and claimed by
     * somebody other than the previous owner. "A dangling CNAME pointing at
     * the installation is otherwise a cross-tenant takeover."
     */
    case Tombstoned = 'domain.tombstoned';

    /** Verification ran and the record was absent or wrong. */
    case ProofMissing = 'domain.proof_missing';

    /**
     * 🛑 §8.10.6: the two resolvers disagreed. Treated as a failure rather
     * than as a retry, because one resolver seeing a record the other does
     * not is what a partially-propagated takeover looks like.
     */
    case ResolversDisagreed = 'domain.resolvers_disagreed';

    /**
     * 🛑 §8.10.6: "SSRF-hardened, rejecting private and link-local answers."
     * A claim whose CNAME target resolves into the installation's own network
     * is not proof of anything the claimant controls.
     */
    case AnswerNotPublic = 'domain.answer_not_public';

    /**
     * 🛑 §8.10.19: "`includeSubDomains` and `preload` MUST be validation
     * errors on any shared apex or any hostname that is a DNS suffix of
     * another claimed hostname — one tenant must not be able to break HTTPS
     * for another."
     */
    case HstsWouldSpanTenants = 'domain.hsts_would_span_tenants';

    /**
     * 🛑 §8.10.20: "Cross-organisation mounts on one hostname MUST NOT be
     * permitted: everything on one hostname shares one browser origin."
     */
    case SharedOriginCrossTenant = 'domain.shared_origin_cross_tenant';

    /**
     * 🛑 §8.10.20: a shared origin needs "one privacy level across those
     * mounts", compared on what a reader gets rather than on the configured
     * exposure (L-09). The identifier predates the correction and
     * is kept, because §8.1.11's contract already carries it.
     */
    case SharedOriginExposureMismatch = 'domain.shared_origin_exposure_mismatch';

    /**
     * 🛑 §8.1.5: under `DOCUP_UNSAFE_SINGLE_ORIGIN` shared-origin domain mounts
     * are disabled, so a second mount on one hostname is refused (A-01),
     * whether it is a domain mount or a collection member.
     */
    case SharedOriginDisabled = 'domain.shared_origin_disabled';

    /**
     * 🛑 §8.10.21 (RM-749): a hostname whose TLS ends at a device in front of
     * DocUp serves only what every reader may read. A mount, a visibility or
     * a reader policy that would put a non-public page behind it is refused,
     * because that device caches the first reader's page for the next.
     */
    case PassthroughNotPublic = 'domain.passthrough_not_public';

    /** §8.10.3: exactly one canonical mount per project. */
    case CanonicalMountExists = 'domain.canonical_mount_exists';

    /**
     * §10.5: one mount per path prefix of a hostname, held by the
     * `(domain_id, path_prefix)` index. Within one organisation; a second
     * organisation at the prefix is {@see self::SharedOriginCrossTenant}.
     */
    case PathPrefixTaken = 'domain.path_prefix_taken';

    /**
     * §7.3: a path prefix that no request could match. It is stored without
     * a leading or trailing slash, in its canonical form, and its first
     * segment is not reserved. `/api` was stored as sent, and every request
     * below it was a 404 (RM-798, B17-15).
     */
    case PathPrefixMalformed = 'domain.path_prefix_malformed';

    /** A per-domain response header outside §8.10.22's allowlist. */
    case HeaderNotAllowed = 'domain.header_not_allowed';

    /**
     * 🛑 A header value carrying CR, LF or any other control character.
     *
     * This is response splitting, not tidiness. A value containing `\r\n`
     * ends the header the operator meant to set and begins whatever the
     * writer put next — further headers, then a body — on a response the
     * reader's browser attributes to the organisation's own hostname. The
     * refusal is at the write because the edge is not the place to discover
     * it: by then the bytes are already in a response.
     */
    case HeaderValueUnsafe = 'domain.header_value_unsafe';

    /** A single header value longer than §8.10.22's cap. */
    case HeaderValueTooLarge = 'domain.header_value_too_large';

    /** All of a domain's header values together, over the cap. */
    case HeaderBudgetExceeded = 'domain.header_budget_exceeded';

    /**
     * §8.8.10's domains-per-project quota (RM-45): one more hostname would
     * mount a project already at the installation's limit.
     */
    case QuotaExceeded = 'domain.quota_exceeded';

    /** Reclaiming a tombstoned host, or verifying, needs a current token. */
    case TokenStale = 'domain.token_stale';

    /**
     * 🛑 §8.20.1: a preview apex serves previews and nothing else.
     *
     * The preview host's label is `<project>--<version>`, so a project mounted
     * on the preview apex by hand would answer there under a name the preview
     * machinery also generates — and §8.20.1's whole point is that the
     * registrable domain previews are served from is distinct from the one
     * documentation is served from. A mount that blurred the two would put
     * ordinary documentation behind `no-store` and `noindex`, and put a
     * pull request's documentation on a host readers are told to trust.
     */
    case PreviewApexNotMountable = 'domain.preview_apex_not_mountable';

    /**
     * 🛑 §8.20.2's 422.
     *
     * "A preview version **cannot** be attached to a custom domain — the UI
     * refuses and the API returns 422." `RoutingSnapshotLoader` also omits
     * preview versions from every host whose kind is not `preview`, so a
     * preview is absent from the resolver by construction; this refusal is the
     * endpoint's half, so that an endpoint never stores what the resolver
     * ignores.
     *
     * 🛑 Containment by omission is not enough once `version_scope` exists.
     * §10.5's scope is an **allowlist**, and a caller naming a preview slug in
     * it is asking for exactly the attachment §8.20.2 forbids. The loader
     * would still omit the version, so the mount would be silently inert — a
     * configuration that was accepted, is stored, and does nothing. That is
     * worse than a refusal: an operator who was told "created" believes
     * `docs.customer.com` now serves the pull request, and the next person to
     * widen the loader's filter makes it true.
     */
    case PreviewVersionNotMountable = 'domain.preview_version_not_mountable';

    /**
     * Not a value `domain_mounts.mount_exposure` can hold (C-03).
     *
     * §10.5 names §12.3's four levels and `inherit`. The endpoint accepted
     * `private`, which is neither, and the column's ENUM refused it as a 500.
     * An exposure that is a lattice value but would widen the project is a
     * different refusal, `policy.exposure_widens`, which §12.3 already names.
     */
    case ExposureUnknown = 'domain.exposure_unknown';

    /**
     * §10.5's `mode='redirect'` asked for a project with no canonical mount
     * (RM-120 B-81). The redirect's target IS the canonical mount,
     * so without one every request to the hostname would have nowhere to go.
     */
    case RedirectWithoutCanonical = 'domain.redirect_without_canonical';

    /** The stable identifier a refusal carries: the case's value, which callers may match on. */
    public function identifier(): string
    {
        return $this->value;
    }
}
