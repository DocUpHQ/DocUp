<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Domains;

use App\Access\PolicyRefused;
use App\Access\ReaderPolicies;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\OrganisationContext;
use App\Builds\RebuildAfterMove;
use App\Collections\MountExposure;
use App\Models\Certificate;
use App\Models\Domain;
use App\Models\DomainClaim;
use App\Models\DomainMount;
use App\Models\DomainTombstone;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Serving\CanonicalPath;
use App\Serving\HostMatcher;
use App\Support\Invalidation;
use App\Support\Uuid;
use App\Tls\CertificateRefused;
use App\Tls\CertificateStore;
use App\Tls\IssuancePermission;
use App\Tls\PassthroughPolicy;
use App\Tls\PermittedHosts;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The write side of §8.10's domains: claim, prove, serve, release, reclaim.
 *
 * 🛑 **Every refusal here is about one organisation serving another's
 * hostname**, which is why none of them is a warning. §8.10.4 puts proof
 * before "any byte served for a custom hostname"; §8.10.5 keeps a squatter's
 * pending row from blocking the owner; §8.10.9's tombstone keeps a dangling
 * CNAME from becoming a takeover. Those are three faces of one threat and
 * they are enforced in one place.
 *
 * 🛑 **The unique indexes are the arbiter and the checks are the message.**
 * Two organisations proving one hostname in the same second both pass the
 * read and one loses on the write; the violation is re-reported as the same
 * identifier, so a caller sees one answer whichever way it was caught.
 */
final readonly class Domains
{
    /**
     * @param  DomainLedger  $ledger  each hostname's history: every claim,
     *                                verification, activation and release
     * @param  OrganisationContext|null  $context  null for the container's
     * @param  ReaderPolicies  $policies  for §8.12.8's rule that a mount's
     *                                    exposure never widens its project's
     */
    public function __construct(
        private DomainLedger $ledger = new DomainLedger,
        private ?OrganisationContext $context = null,
        private ReaderPolicies $policies = new ReaderPolicies,
    ) {}

    /**
     * Add a hostname to an organisation, unproven.
     *
     * 🛑 Unproven on purpose. §8.10.4 forbids serving a byte before proof,
     * and a flow that verified during creation would have to either block on
     * DNS propagation or fail — so the row exists first, the operator
     * publishes the record, and {@see self::verify()} is a separate act.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string|null  $actorId  raw 16 bytes, or null when the system made the change
     *
     * @throws DomainRefused
     */
    public function add(string $organisationId, string $host, string $kind = 'custom', ?string $actorId = null): Domain
    {
        $normalised = Hostname::normalise($host);

        /*
         * A default subdomain is the one name beneath the docs apex that is
         * the installation's to give, so only it skips the beneath-apex
         * rule. Its kind cannot come from a request: the API and the bundle
         * importer both narrow `kind` to `custom` or `apex`.
         */
        $this->assertNotReserved($normalised, beneath: $kind !== 'default_subdomain');
        $this->assertClaimable($organisationId, $normalised);

        $domain = new Domain;

        /*
         * 🛑 A default subdomain is stored proven, as a preview host is: its
         * proof is the installation's ownership of the apex. Proven, it holds
         * `claimed_host`, so the unique index lets one organisation have it.
         * Stored pending, two organisations creating a project called `docs`
         * at the same moment each read no holder and each inserted a row,
         * and serving took whichever came first (RM-798, B17-14).
         */
        $proven = $kind === 'default_subdomain'
            ? ['state' => 'active', 'verification_method' => 'parent_claim', 'verified_at' => now()]
            : ['state' => 'pending'];

        // §8.22.4: the row and the ledger row that audits it commit together.
        DB::transaction(function () use ($domain, $organisationId, $normalised, $kind, $actorId, $proven): void {
            $domain->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $organisationId,
                'host' => $normalised,
                'kind' => $kind === 'custom' && Hostname::looksLikeApex($normalised) ? 'apex' : $kind,
                'verification_token' => Challenge::token(),
                ...$proven,
            ]);

            try {
                $domain->save();
            } catch (UniqueConstraintViolationException) {
                throw DomainRefused::of(DomainRejection::HostClaimed, $normalised);
            }

            $this->ledger->record($organisationId, $domain->id, $normalised, 'claimed', ['kind' => $domain->kind], $actorId);

            /*
             * 🛑 The organisation's own tombstone on this host is used up
             * here, on every path that adds a hostname (RM-593, §8.10.9).
             * Only reclaim() did, and nothing called it: a host deleted by
             * mistake and added again kept its tombstone, and releasing it
             * again inside 90 days broke the unique index, a 500 that also
             * failed deleting the project or organisation.
             */
            $tombstone = $this->liveTombstone($normalised);

            if ($tombstone instanceof DomainTombstone && $tombstone->organisation_id === $organisationId) {
                $this->acrossTenants(static fn () => $tombstone->delete());

                $this->ledger->record($organisationId, $domain->id, $normalised, 'reclaimed', [], $actorId);
            }
        });

        /*
         * §8.10.16 names **adding** among the operations that must take
         * effect with no reload. A custom host is still pending here and so
         * is not yet eligible for a certificate, but a default subdomain
         * added for a new project is eligible immediately — and waiting for
         * the set's TTL would leave it without HTTPS for a minute after
         * creation.
         */
        PermittedHosts::invalidate();

        return $domain;
    }

    /**
     * Run §8.10.4's proofs and, on success, make the host servable.
     *
     * 🛑 `prove()`, not `verify()`, and the name is load-bearing. §8.19.3 has
     * exactly one call site for `SignatureScheme::verify()` and the gate that
     * enforces it greps `app/` for the bare literal `->verify(` — a proxy, and
     * `ArchitectureTest` records why a method is renamed rather than the
     * allowlist widened: "an allowlist that grows by one legitimate case per
     * phase stops being a gate". Renaming here keeps the gate narrow and reads
     * better against §8.10.4's own word, which is *proof*.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system made the change
     *
     * @throws DomainRefused when the proof is absent or the resolvers disagreed
     */
    public function prove(Domain $domain, DomainVerifier $verifier, ?string $actorId = null): Domain
    {
        $result = $verifier->check($domain);

        if (! $result->passed) {
            throw DomainRefused::of(match ($result->outcome) {
                Outcome::Disagreed => DomainRejection::ResolversDisagreed,
                default => DomainRejection::ProofMissing,
            }, $result->detail);
        }

        // Re-checked at the moment of proof, not only at creation: a
        // competing organisation may have proven the same host in between,
        // and the index below is what actually decides it.
        $this->assertClaimable($domain->organisation_id, $domain->host, $domain->id);

        // §8.22.4: the new state and the ledger rows that audit it commit together.
        DB::transaction(function () use ($domain, $result, $actorId): void {
            try {
                $domain->forceFill([
                    'state' => 'active',
                    'verification_method' => $result->method->value,
                    'verified_at' => now(),
                    'last_checked_at' => now(),
                    'check_failures' => 0,
                    'failing_since' => null,
                    'suspended_at' => null,
                    'next_check_at' => now()->addDay(),
                ])->save();
            } catch (UniqueConstraintViolationException) {
                // 🛑 §8.10.5's index got there first: another organisation proved
                // this hostname between the check above and this write.
                throw DomainRefused::of(DomainRejection::HostClaimed, $domain->host);
            }

            $this->ledger->record($domain->organisation_id, $domain->id, $domain->host, 'verified', [
                'method' => $result->method->value,
            ], $actorId);

            $this->ledger->record($domain->organisation_id, $domain->id, $domain->host, 'activated', [], $actorId);
        });

        $this->bumpRouting($domain);

        return $domain;
    }

    /**
     * 🛑 §8.10.9: release a hostname into a 90-day tombstone.
     *
     * The domain row goes; the tombstone stays, naming the organisation that
     * may reclaim. Deleting the domain without the tombstone is the
     * cross-tenant takeover the requirement describes — the CNAME outlives
     * the row, and without a tombstone anybody may claim what it points at.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system made the change
     */
    public function release(Domain $domain, ?string $actorId = null): ?DomainTombstone
    {
        return DB::transaction(function () use ($domain, $actorId): ?DomainTombstone {
            $organisationId = $domain->organisation_id;
            $host = $domain->host;

            /*
             * 🛑 §8.10.5 (RM-499): a hostname nobody proved leaves no
             * tombstone. The tombstone protects a CNAME that once served, so
             * that no other tenant can catch its traffic; an unproven name
             * never served. Writing one let any organisation add a hostname
             * it did not own, release it, and lock the real owner out for 90
             * days, its proof included, which §8.10.5 forbids an unproven row
             * to do. The release is still in the ledger. A project's own
             * subdomain is proved by the installation's apex and served from
             * the moment it existed, so it is tombstoned like a proved one.
             */
            if ($domain->verified_at === null && $domain->kind !== 'default_subdomain') {
                $this->ledger->record($organisationId, null, $host, 'released', ['unproven' => true], $actorId);
                $this->bumpRouting($domain);
                $this->detachEveryMount($domain, $actorId);
                $this->revokeCertificates($domain);
                $domain->delete();

                return null;
            }

            /*
             * A lapsed tombstone for the same host is deleted first. The
             * unique index is on `host` alone — see the migration for why —
             * so a host released, left to lapse and released again would
             * otherwise collide with its own expired row.
             */
            // A lapsed tombstone, and this organisation's own (RM-593), make way for the new one.
            $this->acrossTenants(function () use ($host, $organisationId): void {
                DomainTombstone::query()
                    ->where('host', $host)
                    ->where(static fn ($stale) => $stale->where('expires_at', '<=', now())->orWhere('organisation_id', $organisationId))
                    ->delete();
            });

            $tombstone = new DomainTombstone;

            $tombstone->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $organisationId,
                'host' => $host,
                'released_at' => now(),
                /*
                 * §8.22.8's one block. `DomainTombstone::DAYS` stays as
                 * §20.3's documented default, asserted equal to the block
                 * by `RetentionRegistryTest`.
                 */
                'expires_at' => now()->addDays(
                    app(Retention::class)->days(RetentionClass::DomainTombstones),
                ),
            ])->save();

            $this->ledger->record($organisationId, null, $host, 'released', [
                'expires_at' => $tombstone->expires_at?->toIso8601String(),
            ], $actorId);

            $this->bumpRouting($domain);
            $this->detachEveryMount($domain, $actorId);
            $this->revokeCertificates($domain);

            $domain->delete();

            return $tombstone;
        });
    }

    /**
     * 🛑 §8.10.9: reclaim a tombstoned hostname — the previous owner only,
     * and "always with a freshly issued token".
     *
     * The fresh token is not ceremony. The old token was published in public
     * DNS for as long as the domain existed, so anybody who looked it up
     * once could still produce it; reusing it would let a passer-by prove
     * control of a hostname they merely watched.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string|null  $actorId  raw 16 bytes, or null when the system made the change
     *
     * @throws DomainRefused
     */
    public function reclaim(string $organisationId, string $host, ?string $actorId = null): Domain
    {
        $normalised = Hostname::normalise($host);

        $tombstone = $this->liveTombstone($normalised);

        if ($tombstone instanceof DomainTombstone && $tombstone->organisation_id !== $organisationId) {
            throw DomainRefused::of(DomainRejection::Tombstoned, $normalised);
        }

        // add() uses up the organisation's own tombstone (RM-593): one path, whichever is called.
        return $this->add($organisationId, $normalised, actorId: $actorId);
    }

    /**
     * Prove an organisation-level parent claim (§8.10.4).
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string|null  $actorId  raw 16 bytes, or null when the system made the change
     *
     * @throws DomainRefused
     */
    public function claimParent(string $organisationId, string $apex, ?string $actorId = null): DomainClaim
    {
        $normalised = Hostname::normalise($apex);

        $this->assertNotReserved($normalised);
        $this->assertApexClaimable($organisationId, $normalised);

        $claim = new DomainClaim;

        // §8.22.4: the claim and its audit event commit together.
        DB::transaction(static function () use ($claim, $organisationId, $normalised, $actorId): void {
            $claim->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $organisationId,
                'apex' => $normalised,
                'token' => Challenge::token(),
                'state' => 'pending',
            ])->save();

            self::auditClaim('domain.parent_claimed', $claim, $actorId);
        });

        return $claim;
    }

    /**
     * @param  string|null  $actorId  raw 16 bytes, or null when the system made the change
     *
     * @throws DomainRefused when the apex's TXT record is absent, or another
     *                       organisation proved it first
     */
    public function proveParent(DomainClaim $claim, DomainVerifier $verifier, ?string $actorId = null): DomainClaim
    {
        if (! $verifier->checkClaim($claim)) {
            throw DomainRefused::of(DomainRejection::ProofMissing, Challenge::txtName($claim->apex));
        }

        // Asked again at proof: another organisation may have proved a
        // nested apex since this claim was made.
        $this->assertApexClaimable($claim->organisation_id, $claim->apex);

        // §8.22.4: the proof and its audit event commit together.
        DB::transaction(static function () use ($claim, $actorId): void {
            try {
                $claim->forceFill([
                    'state' => 'verified',
                    'verified_at' => now(),
                    'last_checked_at' => now(),
                ])->save();
            } catch (UniqueConstraintViolationException) {
                throw DomainRefused::of(DomainRejection::ParentClaimed, $claim->apex);
            }

            self::auditClaim('domain.parent_verified', $claim, $actorId);
        });

        return $claim;
    }

    /**
     * Revoke a parent claim whose record has gone (RM-592, §8.10.4).
     *
     * Its hosts no longer stand on it: each must prove itself by its own
     * record at its next check, and the apex can be claimed again.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     */
    public function revokeClaim(DomainClaim $claim, ?string $actorId = null): void
    {
        // §8.22.4: the revocation and its audit event commit together.
        DB::transaction(static function () use ($claim, $actorId): void {
            $claim->forceFill(['state' => 'revoked', 'verified_at' => null, 'revoked_at' => now()])->save();

            self::auditClaim('domain.parent_revoked', $claim, $actorId);
        });

        PermittedHosts::invalidate();
    }

    /**
     * Record a parent claim's audit event. A parent claim has no `domain_events`
     * row, so unlike a domain it is audited here and not through the ledger.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system made the change
     */
    private static function auditClaim(string $action, DomainClaim $claim, ?string $actorId): void
    {
        Audit::record(
            action: $action,
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $claim->organisation_id,
            actorId: $actorId,
            subjectType: 'domain_claim',
            subjectId: $claim->id,
        );
    }

    /**
     * 🛑 §7.3: refuse a path prefix that no request could match.
     *
     * The matcher compares a request path, with its leading slash taken off,
     * segment by segment against the stored prefix. `/api` and `api/` never
     * equal `api`, so they were stored and every request below them was a
     * 404; if the mount was the project's first, its canonical address was
     * dead too. A first segment of `_` or `.well-known` is refused by the
     * resolver before any mount is looked at (RM-798, B17-15).
     *
     * @throws DomainRefused
     */
    private static function assertPathPrefixRoutable(string $pathPrefix): void
    {
        if ($pathPrefix === '') {
            return;
        }

        $firstSegment = explode('/', $pathPrefix)[0];

        if (str_starts_with($pathPrefix, '/') || str_ends_with($pathPrefix, '/')
            || CanonicalPath::reject('/'.$pathPrefix) !== null
            || in_array($firstSegment, ['_', '.well-known'], true)) {
            throw DomainRefused::of(DomainRejection::PathPrefixMalformed, 'not a routable path prefix: '.$pathPrefix);
        }
    }

    /**
     * Mount a project on a proven domain (§8.10.2, §8.10.3).
     *
     * 🛑 §8.10.2: the first mount of a project is canonical, every later one
     * serves.
     *
     * > "For every subsequent verified domain, `mode` MUST default to
     * > **`serve`**: every verified domain answers 200, with an automatic
     * > `rel=canonical` to the project's canonical mount. Read the Docs'
     * > canonical-plus-301 behaviour is rejected as the default because it
     * > makes mandatory requirement G6 decorative."
     *
     * @param  string  $exposure  🛑 one of {@see MountExposure::VALUES}, and
     *                            narrowing only (§8.12.8, §12.3)
     * @param  list<string>|null  $versionScope  §10.5's allowlist of version
     *                                           slugs; null exposes every
     *                                           version the project serves
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws DomainRefused
     * @throws PolicyRefused `policy.exposure_widens`, for an exposure that
     *                       would widen the project's visibility
     */
    public function mount(
        Domain $domain,
        Project $project,
        string $pathPrefix = '',
        string $exposure = 'inherit',
        ?array $versionScope = null,
        ?string $actorId = null,
        bool $redirect = false,
    ): DomainMount {
        /*
         * 🛑 §8.20.1's distinct registrable domain, enforced at the one
         * write path that could breach it.
         *
         * Preview mounts are created by {@see \App\Previews\PreviewHosts},
         * which {@see \App\Previews\PreviewVersions} calls when a pull
         * request opens; nothing else may put a project on the preview apex.
         * 🛑 This sentence named `PreviewVersions` while nothing anywhere
         * created the row, so the preview apex had no writer at all and
         * every preview was unreachable — a comment describing the intention
         * and contradicted by the code it sits in.
         *
         * Checked before the canonical-mode decision below, because a
         * refusal that happened after would already have decided whether
         * this mount was a project's canonical one.
         */
        if ($domain->kind === 'preview') {
            throw DomainRefused::of(
                DomainRejection::PreviewApexNotMountable,
                "{$domain->host} is a preview host; previews are mounted by the pull-request machinery",
            );
        }

        self::assertPathPrefixRoutable($pathPrefix);

        $this->assertDomainSlotAvailable($domain, $project);

        /*
         * 🛑 §8.12.8 and §12.3 at write time (C-03): a per-domain "exposure
         * override MUST be permitted only where it narrows, enforced as an
         * intersection and refused at write time otherwise."
         *
         * Here rather than in the endpoint, so that every caller that mounts a
         * project meets the same refusal. The read side intersects, so a stored
         * `public` would never open a `members` project, but an operator who saved
         * it would believe the project was public on this hostname.
         *
         * The vocabulary first, because an unknown value is no narrowing
         * question at all. Then the access namespace's own check, so the
         * refusal is `policy.exposure_widens`, the identifier §8.1.11's
         * contract and corpus `authz-005` already give it, rather than a third
         * spelling of the same rule.
         */
        if (! MountExposure::isKnown($exposure)) {
            throw DomainRefused::of(
                DomainRejection::ExposureUnknown,
                $exposure.' is not one of '.implode(', ', MountExposure::VALUES),
            );
        }

        $this->policies->assertOverrideNarrows($exposure, $project->visibility);

        $versionScope = $this->assertScopeNamesNoPreview($project, $versionScope);

        $hasCanonical = DomainMount::query()
            ->where('project_id', $project->id)
            ->where('mode', 'canonical')
            ->exists();

        /*
         * 🛑 §10.5's third mode, §8.11.1's host canonicalisation (RM-120
         * B-81): every request to this mount is answered with a 301 to
         * the project's canonical mount. It needs one to point at, so asking
         * for it first is refused rather than stored as a hostname that
         * answers nothing.
         */
        if ($redirect && ! $hasCanonical) {
            throw DomainRefused::of(
                DomainRejection::RedirectWithoutCanonical,
                "{$project->slug} has no canonical mount for {$domain->host} to redirect to",
            );
        }

        $mount = new DomainMount;

        $mount->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $domain->organisation_id,
            'domain_id' => $domain->id,
            'project_id' => $project->id,
            'path_prefix' => $pathPrefix,
            'mode' => match (true) {
                ! $hasCanonical => 'canonical',
                $redirect => 'redirect',
                default => 'serve',
            },
            'mount_exposure' => $exposure,
            /*
             * Encoded here rather than cast on the model, because
             * {@see \App\Previews\PreviewHosts} already writes this column with
             * an explicit `json_encode` and {@see \App\Serving\RoutingSnapshotLoader}
             * reads it with an explicit decode. Adding an array cast would
             * change what the other writer produces for no gain; two writers
             * agreeing is worth more than one of them being prettier.
             */
            'version_scope' => $versionScope === null
                ? null
                : json_encode($versionScope, JSON_THROW_ON_ERROR),
            'position' => 0,
        ]);

        /*
         * 🛑 The row, §8.10.20's check of the hostname it joins and the audit
         * entry commit together or not at all (L-09, §8.22.4).
         *
         * Saved first and checked afterwards, outside any transaction, a refused
         * mount would stay in the table with no audit entry and no routing bump,
         * and be served once the hostname's snapshot was next built: a refusal
         * that reported an error and did the thing anyway. §8.1.5's single-origin
         * refusal is one of those checks, made by {@see SharedOrigin::admit()} so
         * that a collection member meets it too.
         */
        DB::transaction(function () use ($domain, $project, $mount, $pathPrefix, $exposure, $versionScope, $actorId): void {
            SharedOrigin::lock($domain);

            try {
                $mount->save();
            } catch (UniqueConstraintViolationException $collision) {
                throw DomainRefused::of(self::collisionRule($collision, $project, $domain), 'refused by the database index');
            }

            SharedOrigin::admit($domain);

            /*
             * 🛑 Audited. Putting a project on a hostname decides who can reach which
             * documentation at which address, and §8.22.1's audit log is for exactly
             * that.
             */
            Audit::record(
                action: 'domain.mounted',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $domain->organisation_id,
                actorId: $actorId,
                subjectType: 'domain_mount',
                subjectId: $mount->id,
                payload: [
                    'host' => $domain->host,
                    'project' => Uuid::toText($project->id),
                    'path_prefix' => $pathPrefix,
                    'mode' => $mount->mode,
                    'exposure' => $exposure,
                    'version_scope' => $versionScope,
                ],
            );
        });

        /*
         * After the commit. The bump ends by
         * clearing a cache, which is not transactional: cleared before the
         * commit, it could be refilled by a concurrent request from the rows
         * as they stood before this mount existed.
         */
        $this->bumpRouting($domain);

        /*
         * 🛑 Refreshed before returning, because `is_indexable` and
         * `canonical_for_project_id` are **generated** columns (§10.5) and an
         * `INSERT` does not bring them back. Returned unrefreshed, the API's
         * 201 body carried `is_indexable: null` for a mount that is indexable —
         * a derived field misreported at exactly the moment a provisioning
         * script reads it.
         */
        $mount->refresh();

        return $mount;
    }

    /**
     * The rule a mount broke when the database's unique index refused it.
     *
     * Named by the index that fired, as `Collections::attach()` learned to.
     * The message carries the INSERT with its bindings, and a project's first
     * mount binds `mode` to 'canonical', so matching the bare word named every
     * collision on a first mount the canonical rule: a second organisation at
     * a taken prefix included (RM-250).
     */
    private static function collisionRule(UniqueConstraintViolationException $collision, Project $project, Domain $domain): DomainRejection
    {
        if (str_contains($collision->getMessage(), 'domain_mounts_canonical_unique')) {
            return DomainRejection::CanonicalMountExists;
        }

        // §8.10.20: a hostname is one organisation's.
        if ($project->organisation_id !== $domain->organisation_id) {
            return DomainRejection::SharedOriginCrossTenant;
        }

        return DomainRejection::PathPrefixTaken;
    }

    /**
     * Detach a project from a hostname.
     *
     * 🛑 §8.10.2's invariant is maintained **by promotion, not by refusal.**
     * That clause makes "exactly one canonical mount" true "from the moment a
     * project exists", so a project that still has mounts must still have a
     * canonical one. Detaching the canonical mount and leaving the rest would
     * produce a project whose every remaining mount is `serve` — each emitting
     * `rel=canonical` to a mount that no longer exists and each deriving
     * `is_indexable = false`, so the project would be reachable on three
     * hostnames and indexable on none. Refusing instead would be the other
     * defensible answer and is rejected: there is no promote endpoint for the
     * operator to use first, so the refusal would be a dead end rather than a
     * correction.
     *
     * The successor is the lowest `position`, then the lowest id — a total
     * order, because a tie broken arbitrarily is a canonical host that depends
     * on row order.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     */
    public function unmount(DomainMount $mount, ?string $actorId = null): void
    {
        $domain = $mount->domain;

        if (! $domain instanceof Domain) {
            /*
             * Unreachable: `domain_mounts.domain_id` is a non-nullable foreign
             * key. Asserted rather than assumed, and deliberately **not** a
             * `DomainRefused` — a refusal identifier is part of the public API
             * contract (§8.19.1) and this is a broken row, not a decision a
             * caller can act on. The alternative is `?->` on the three calls
             * below, each of which would then silently skip its invalidation
             * and leave a detached mount still being served.
             */
            throw new \LogicException('domain_mounts row with no domain: '.Uuid::toText($mount->id));
        }

        $projectId = $mount->project_id;
        $wasCanonical = $mount->mode === 'canonical';

        $promoted = DB::transaction(function () use ($domain, $mount, $projectId, $wasCanonical, $actorId): ?DomainMount {
            $promoted = $this->detach($domain, $mount, $projectId, $wasCanonical, $actorId);

            /*
             * 🛑 §8.22.4 (RM-230): the audit entry and the ledger record commit
             * with the change they record. Written after the commit, a failure
             * between the two left an unmount with no record of it.
             */
            /*
             * 🛑 The **audit** log, not the domain ledger, and the distinction is
             * the enum's. `domain_events.event` is a closed set describing a
             * hostname's own lifecycle — claimed, verified, released, reclaimed,
             * `mode_changed` — and a detachment is none of those: the hostname is
             * unchanged, a project stopped being served on it. Widening that enum
             * to carry mount bookkeeping would make a hash-chained lifecycle record
             * into a general-purpose event table. §8.22.1's dashboard audit log is
             * where an operator's configuration changes belong, which is also where
             * {@see \App\Composition\Mounts} records the component equivalents.
             */
            Audit::record(
                action: 'domain.unmounted',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $mount->organisation_id,
                actorId: $actorId,
                subjectType: 'domain_mount',
                subjectId: $mount->id,
                payload: [
                    'host' => $domain->host,
                    'project' => Uuid::toText($projectId),
                    'path_prefix' => $mount->path_prefix,
                    'was_canonical' => $wasCanonical,
                ],
            );

            return $promoted;
        });

        /*
         * The detached project is bumped explicitly, because
         * {@see self::bumpRouting()} walks the domain's *current* mounts and
         * the one that named this project has just gone. Without this line the
         * project a host no longer serves would keep serving it from a cached
         * snapshot until the epoch moved for some other reason — a detachment
         * that appears to do nothing.
         */
        Invalidation::bumpRouting($projectId, 'domain', $mount->organisation_id);
        RebuildAfterMove::schedule($projectId, $actorId);

        $this->bumpRouting($domain);

    }

    /**
     * Set or clear a domain's HSTS policy (§8.10.19, RM-598).
     *
     * 🛑 The one write path, and checked by HstsPolicy::assertUsable() against
     * every other hostname claimed beneath this one. Nothing could set the
     * policy but SQL, so the check the tests prove was never run, and a value
     * written by hand could send `includeSubDomains` or `preload` for
     * another tenant's hostnames.
     *
     * @param  int|null  $maxAge  null turns HSTS off
     * @param  string|null  $actorId  raw 16 bytes, or null when an operator ran a command
     *
     * @throws DomainRefused when the policy would decide HTTPS for another tenant, or is out of range
     */
    public function setHsts(Domain $domain, ?int $maxAge, bool $includeSubdomains, bool $preload, ?string $actorId = null): Domain
    {
        // Every organisation's hostnames and parent claims beneath this one; assertUsable() decides which sit under it.
        $others = array_values(array_map(static fn (mixed $host): string => is_string($host) ? $host : '', [
            ...DB::table('domains')->where('host', 'like', '%.'.$domain->host)->pluck('host')->all(),
            ...DB::table('domain_claims')->where('apex', 'like', '%.'.$domain->host)->whereNotNull('verified_at')->pluck('apex')->all(),
        ]));

        HstsPolicy::assertUsable($domain, $maxAge, $includeSubdomains, $preload, $others);

        // §8.22.4: the policy and its audit event commit together.
        DB::transaction(function () use ($domain, $maxAge, $includeSubdomains, $preload, $actorId): void {
            $domain->forceFill([
                'hsts_max_age' => $maxAge,
                'hsts_include_subdomains' => $maxAge !== null && $includeSubdomains,
                'hsts_preload' => $maxAge !== null && $preload,
            ])->save();

            Audit::record(
                action: 'domain.hsts_set',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $domain->organisation_id,
                actorId: $actorId,
                subjectType: 'domain',
                subjectId: $domain->id,
                payload: ['max_age' => $maxAge, 'include_subdomains' => $includeSubdomains, 'preload' => $preload],
            );

            $this->bumpRouting($domain);
        });

        return $domain;
    }

    /**
     * 🛑 Set a domain's TLS mode (§8.10.21, RM-749): `managed`, where DocUp's
     * edge terminates TLS, or `passthrough`, where a device in front of it
     * does.
     *
     * The write path the guide's passthrough instruction names. Nothing could
     * set the mode but SQL, so PassthroughPolicy's refusal of a non-public
     * project never ran. Passthrough is refused while any project on the
     * hostname turns an anonymous reader away; SharedOrigin keeps it so when
     * a mount, a visibility or a reader policy changes later.
     *
     * @param  'managed'|'passthrough'  $mode
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws CertificateRefused when passthrough is asked for a hostname serving a non-public project
     */
    public function setTlsMode(Domain $domain, string $mode, ?string $actorId = null): Domain
    {
        DB::transaction(function () use ($domain, $mode, $actorId): void {
            SharedOrigin::lock($domain);

            if ($mode === 'passthrough') {
                PassthroughPolicy::assertUsable($domain);
            }

            $from = $domain->tls_mode;
            $domain->forceFill(['tls_mode' => $mode])->save();

            Audit::record(
                action: 'domain.tls_mode_set',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $domain->organisation_id,
                actorId: $actorId,
                subjectType: 'domain',
                subjectId: $domain->id,
                payload: ['from' => $from, 'to' => $mode],
            );

            $this->bumpRouting($domain);
        });

        // The permission endpoint's cached answer for this host is now wrong.
        IssuancePermission::forgetVerdict($domain->host);

        return $domain;
    }

    /**
     * Withdraw every certificate a released domain had in service (RM-611,
     * §8.10.6, §8.10.9).
     *
     * 🛑 Here, on every release, and not only when a project or organisation
     * was deleted. An imported certificate stayed active after its domain was
     * released, the edge kept completing handshakes with the old owner's key,
     * and a stored row wins over issuance, so the next owner's readers were
     * given a certificate they do not trust and whose key somebody else holds.
     *
     * @return int how many were revoked
     */
    public function revokeCertificates(Domain $domain): int
    {
        $store = app(CertificateStore::class);
        $revoked = 0;

        $certificates = $this->acrossTenants(static fn () => Certificate::query()
            ->where('state', 'active')
            ->where(static fn ($query) => $query->where('domain_id', $domain->id)->orWhere('host', $domain->host))
            ->get());

        foreach ($certificates as $certificate) {
            $store->revoke($certificate, 'the domain it served was released (SPEC 8.10.9)');
            $revoked++;
        }

        return $revoked;
    }

    /**
     * Detach every mount of a domain being released, as unmount() would.
     *
     * 🛑 RM-599 (§8.10.2): the foreign key removed them, and a project whose
     * canonical mount went with the domain got no successor, so every other
     * address of it answered noindex with no canonical link, and its pages
     * dropped out of search with nothing said; no `domain.unmounted` was
     * written either. Inside release()'s transaction, after its routing bump,
     * which named every project these mounts served.
     */
    private function detachEveryMount(Domain $domain, ?string $actorId): void
    {
        foreach (DomainMount::query()->where('domain_id', $domain->id)->orderBy('id')->get() as $mount) {
            $wasCanonical = $mount->mode === 'canonical';
            $this->detach($domain, $mount, $mount->project_id, $wasCanonical, $actorId);

            Audit::record(
                action: 'domain.unmounted',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $mount->organisation_id,
                actorId: $actorId,
                subjectType: 'domain_mount',
                subjectId: $mount->id,
                payload: [
                    'host' => $domain->host,
                    'project' => Uuid::toText($mount->project_id),
                    'path_prefix' => $mount->path_prefix,
                    'was_canonical' => $wasCanonical,
                    'released' => true,
                ],
            );
        }
    }

    /**
     * The detachment itself: lock, delete, reconcile, and promote a successor
     * when the canonical mount went. Inside unmount()'s transaction.
     */
    private function detach(Domain $domain, DomainMount $mount, string $projectId, bool $wasCanonical, ?string $actorId): ?DomainMount
    {
        // 🛑 First, before the DELETE: SharedOrigin::lock() says why.
        SharedOrigin::lock($domain);

        $mount->delete();

        /*
         * 🛑 §8.10.20's derived flag, in the transaction that changed the
         * mount set. {@see SharedOrigin::reconcile()} never refuses: re-running
         * the mount-time checks after the delete had committed would throw for a
         * hostname whose remaining mounts already disagree, and skip the routing
         * bump and the audit entry below.
         */
        SharedOrigin::reconcile($domain);

        if (! $wasCanonical) {
            return null;
        }

        return $this->promoteSuccessor($projectId, $mount->organisation_id, $actorId);
    }

    /**
     * 🛑 §8.10.2 and §8.10.3: after a project's canonical mount goes, the next
     * of its mounts becomes canonical, and the domain ledger records it.
     *
     * Public because two things remove a canonical mount: unmounting a domain
     * and taking a project out of a collection, whose member mount is the
     * canonical one for a Read the Docs subproject. The collection path had a
     * copy without this step (RM-493), so the project was left with no
     * canonical address: `is_indexable` derives from the canonical mode, so
     * its only site became noindex, with no `rel=canonical` and nothing for a
     * redirect mount to point at. Call it inside the transaction that deleted
     * the mount.
     *
     * The promotion IS a `mode_changed`, the ledger's own words for it,
     * because it changes which hostname is the canonical answer for a
     * project, which is exactly what §10.5 says this chain records; it is
     * filed under the **promoted** mount's own hostname, which is usually not
     * the one just detached.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string  $organisationId  raw 16 bytes
     */
    public function promoteSuccessor(string $projectId, string $organisationId, ?string $actorId = null): ?DomainMount
    {
        $successor = DomainMount::query()
            ->where('project_id', $projectId)
            ->orderBy('position')
            ->orderBy('id')
            ->first();

        if (! $successor instanceof DomainMount) {
            return null;
        }

        $successor->forceFill(['mode' => 'canonical'])->save();

        $successorDomain = $successor->domain;

        if ($successorDomain instanceof Domain) {
            $this->ledger->record(
                $organisationId,
                $successor->domain_id,
                $successorDomain->host,
                'mode_changed',
                [
                    'project' => Uuid::toText($projectId),
                    'to' => 'canonical',
                    'because' => 'the canonical mount was detached',
                ],
                $actorId,
            );
        }

        return $successor;
    }

    /**
     * 🛑 §8.20.2: a preview version may not be named in a mount's version scope.
     *
     * The refusal names the **first** offending slug rather than listing them
     * all, because the fix is per slug and a caller correcting a list wants to
     * know which entry to remove. An unknown slug is deliberately NOT refused:
     * §10.5's scope is an allowlist of names, a version may be created after
     * the mount (a provisioning script that mounts first and builds second is
     * the normal shape), and refusing a name that does not exist yet would make
     * ordering a hidden requirement.
     *
     * @param  list<string>|null  $versionScope
     * @return list<string>|null the scope, with duplicates removed and order kept
     *
     * @throws DomainRefused
     */
    private function assertScopeNamesNoPreview(Project $project, ?array $versionScope): ?array
    {
        if ($versionScope === null) {
            return null;
        }

        $slugs = array_values(array_unique(array_filter(
            array_map('trim', $versionScope),
            static fn (string $slug): bool => $slug !== '',
        )));

        if ($slugs === []) {
            /*
             * An empty allowlist would expose nothing, which is a mount that
             * serves 404 for every version. Treated as "no scope" rather than
             * refused, because `[]` is what a client's empty form field
             * produces and the intent is unambiguous.
             */
            return null;
        }

        /** @var list<string> $previews */
        $previews = array_values(
            ProjectVersion::query()
                ->where('project_id', $project->id)
                ->where('kind', 'preview')
                ->whereIn('slug', $slugs)
                ->pluck('slug')
                ->all(),
        );

        foreach ($slugs as $slug) {
            if (in_array($slug, $previews, true)) {
                throw DomainRefused::of(
                    DomainRejection::PreviewVersionNotMountable,
                    "{$slug} is a pull-request preview; previews are served only from the preview apex",
                );
            }
        }

        return $slugs;
    }

    /**
     * 🛑 §8.10.4 and §8.10.5, before a row is written.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string|null  $exceptDomainId  raw 16 bytes; the row being verified
     *
     * @throws DomainRefused
     */
    private function assertClaimable(string $organisationId, string $host, ?string $exceptDomainId = null): void
    {
        $this->acrossTenants(function () use ($organisationId, $host, $exceptDomainId): void {
            /*
             * 🛑 Only PROVEN rows block, which is §8.10.5's whole point: "An
             * unconditional unique index lets a squatter's pending row block
             * the legitimate owner." A pending row belonging to anybody is
             * invisible here, and the generated column makes that structural
             * rather than a matter of this query being written correctly.
             */
            $proven = Domain::query()
                ->whereNotNull('claimed_host')
                ->where('host', $host)
                ->when($exceptDomainId !== null, static fn ($query) => $query->whereKeyNot($exceptDomainId))
                ->first();

            if ($proven instanceof Domain && $proven->organisation_id !== $organisationId) {
                throw DomainRefused::of(DomainRejection::HostClaimed, $host);
            }

            $apexes = Hostname::parentApexes($host);

            if ($apexes !== []) {
                $parent = DomainClaim::query()
                    ->whereNotNull('active_apex')
                    ->whereIn('apex', $apexes)
                    ->where('organisation_id', '!=', $organisationId)
                    ->first();

                if ($parent instanceof DomainClaim) {
                    throw DomainRefused::of(DomainRejection::ParentClaimed, $parent->apex);
                }
            }

            $tombstone = $this->liveTombstone($host);

            if ($tombstone instanceof DomainTombstone && $tombstone->organisation_id !== $organisationId) {
                throw DomainRefused::of(DomainRejection::Tombstoned, $host);
            }
        });
    }

    /**
     * 🛑 §8.10.4: a parent claim neither inside nor around another
     * organisation's proven claim.
     *
     * The unique index compares whole names, so `corp.com` for one
     * organisation and `eng.corp.com` for another were both proven. Each
     * then refused the other's hosts beneath `eng.corp.com`, and as claims
     * cannot be withdrawn that part of the domain stayed unusable. So the
     * host rules apply to the apex (a claim above it, a proven host, a
     * tombstone), and a claim below it held by another organisation refuses
     * it too: the nesting is refused in either order (RM-798, B17-17).
     *
     * @param  string  $organisationId  raw 16 bytes
     *
     * @throws DomainRefused
     */
    private function assertApexClaimable(string $organisationId, string $apex): void
    {
        $this->assertClaimable($organisationId, $apex);

        $nested = $this->acrossTenants(static fn (): ?DomainClaim => DomainClaim::query()
            ->whereNotNull('active_apex')
            ->where('active_apex', 'like', '%.'.addcslashes($apex, '%_\\'))
            ->where('organisation_id', '!=', $organisationId)
            ->first());

        if ($nested instanceof DomainClaim) {
            throw DomainRefused::of(DomainRejection::ParentClaimed, $nested->apex);
        }
    }

    /** The unexpired tombstone on a host, if any. */
    private function liveTombstone(string $host): ?DomainTombstone
    {
        return $this->acrossTenants(static fn (): ?DomainTombstone => DomainTombstone::query()
            ->where('host', $host)
            ->where('expires_at', '>', now())
            ->first());
    }

    /**
     * The installation's own apexes, and every name beneath them, are not
     * claimable by a tenant.
     *
     * 🛑 RM-175 (S2-14): equal **or under**. A claim for `victim.<docs apex>`
     * is another tenant's default subdomain, and {@see HostMatcher}
     * tries a custom domain before the default subdomain, so one DNS mistake
     * (a wildcard TXT, a delegated sub-zone) would let the claim shadow it.
     * Beneath the app or asset host it would plant documentation under the
     * dashboard's own registrable name (§8.1.4). Verification alone is not
     * the defence here, because the operator's DNS is what it trusts.
     *
     * @param  bool  $beneath  false only for the installation's own default subdomain
     *
     * @throws DomainRefused
     */
    private function assertNotReserved(string $host, bool $beneath = true): void
    {
        foreach (['docs', 'preview', 'app', 'assets'] as $key) {
            $origin = config('docup.origins.'.$key);

            if (! is_string($origin) || $origin === '') {
                continue;
            }

            $apex = parse_url($origin, PHP_URL_HOST);
            $apex = is_string($apex) ? $apex : $origin;

            $apex = strtolower(rtrim($apex, '.'));

            if ($host === $apex || ($beneath && str_ends_with($host, '.'.$apex))) {
                throw DomainRefused::of(DomainRejection::HostReserved, $host);
            }
        }
    }

    /**
     * 🛑 §8.6.6, §10.5 (RM-533): a renamed version stays in the scopes that
     * listed it.
     *
     * A scope is a stored list of slugs. A rename left the old one there, so
     * the version was no longer in the scope of any domain that named it:
     * a customer's site was down until somebody remounted it. Call it inside
     * the rename's transaction, which bumps the project's routing epoch.
     *
     * The old slug is kept as well when another version of the project, in
     * another language, still has it, because a scope names slugs, not
     * versions.
     *
     * @param  string  $projectId  raw 16 bytes
     * @return int how many mounts changed
     */
    public function followVersionRename(string $projectId, string $from, string $to, ?string $actorId = null): int
    {
        $stillHeld = DB::table('project_versions')->where('project_id', $projectId)->where('slug', $from)->whereNull('deleted_at')->exists();
        $changed = 0;

        foreach (DomainMount::query()->where('project_id', $projectId)->whereNotNull('version_scope')->get() as $mount) {
            $scope = json_decode((string) $mount->version_scope, true);

            if (! is_array($scope) || ! in_array($from, $scope, true)) {
                continue;
            }

            $scope = array_filter($scope, is_string(...));

            $next = array_values(array_unique([
                ...array_filter($scope, static fn (mixed $slug): bool => $stillHeld || $slug !== $from),
                $to,
            ]));

            $mount->forceFill(['version_scope' => json_encode($next, JSON_THROW_ON_ERROR)])->save();
            $changed++;

            Audit::record(
                action: 'domain.mount_scope_renamed',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $mount->organisation_id,
                actorId: $actorId,
                subjectType: 'domain_mount',
                subjectId: $mount->id,
                payload: ['from' => $from, 'to' => $to, 'version_scope' => $next],
            );
        }

        return $changed;
    }

    /**
     * §8.9.10's epoch, bumped so the resolution cache addresses new keys.
     *
     * §8.10.16: "Adding, verifying, activating, suspending or removing a
     * domain MUST take effect with **no proxy restart, config render or
     * reload**." The epoch is how — nothing is rendered and nothing is
     * purged, the next request simply computes a different cache key.
     */
    private function bumpRouting(Domain $domain): void
    {
        foreach (DomainMount::query()->where('domain_id', $domain->id)->pluck('project_id') as $projectId) {
            if (is_string($projectId)) {
                // 🛑 Through §10.8's one registry, never by incrementing the
                // column here: an architecture test asserts that
                // `Invalidation` is the only thing that moves an epoch.
                Invalidation::bumpRouting($projectId, 'domain', $domain->organisation_id);

                // RM-403: a mount that moved leaves a site built for its old address.
                RebuildAfterMove::schedule($projectId, null);
            }
        }

        /*
         * 🛑 The same sentence of §8.10.16, on the TLS side. The routing
         * epoch is per project, and a domain with no mount yet has no
         * project to bump — which is exactly the state a newly verified
         * domain is in when it first needs a certificate. So the permitted
         * set is invalidated separately, and unconditionally.
         *
         * Without this line a domain verified at 10:00 could not be
         * certified until the set's own TTL lapsed, and §19's exit criterion
         * is "serves valid HTTPS within 60 seconds".
         */
        PermittedHosts::invalidate();

        /*
         * And this host's own verdict, cached for a minute: a handshake just
         * before the change would otherwise keep the old answer until it
         * lapsed (RM-768, B66-4).
         */
        IssuancePermission::forgetVerdict($domain->host);
    }

    /**
     * Run a closure across organisations.
     *
     * 🛑 Required rather than convenient: the questions above are "has
     * **somebody else** proven this host?" and "is there a tombstone from
     * **another** organisation?", and a tenancy scope answers both with
     * "no" by hiding the row. That is the one place a scope would be a
     * security bug rather than a safeguard.
     */
    /**
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $callback
     * @return TReturn
     */
    private function acrossTenants(\Closure $callback): mixed
    {
        $context = $this->context ?? app(OrganisationContext::class);

        return $context->acrossAllOrganisations($callback);
    }

    /**
     * §8.8.10's domains-per-project quota (RM-45, B-22).
     *
     * Counted as distinct hostnames mounting the project, because that is
     * what a domain "per project" is in §10.5's model: a domain belongs to the
     * organisation, and a mount puts a project on it. A second mount of a
     * hostname the project is already on, at another path prefix, is not a
     * new domain and is not counted.
     *
     * @throws DomainRefused
     */
    private function assertDomainSlotAvailable(Domain $domain, Project $project): void
    {
        $configured = config('artifacts.quotas.domains_per_project');

        if (! is_numeric($configured)) {
            return;
        }

        $limit = (int) $configured;

        $mounted = DomainMount::query()
            ->withoutGlobalScopes()
            ->where('project_id', $project->id)
            ->where('domain_id', '!=', $domain->id)
            ->distinct()
            ->count('domain_id');

        if ($mounted >= $limit) {
            throw DomainRefused::of(
                DomainRejection::QuotaExceeded,
                sprintf('domains per project: %d of %d used', $mounted, $limit),
            );
        }
    }
}
