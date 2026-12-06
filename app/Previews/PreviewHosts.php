<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews;

use App\Domains\Challenge;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Serving\HostMatcher;
use App\Support\Invalidation;
use App\Support\Uuid;
use App\Tls\PermittedHosts;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The host a preview is served from, and the only place it is derived (§8.20.1).
 *
 * 🛑 **This class exists because round 1 of Phase 32 built the containment and
 * not the provisioning.** `RoutingSnapshotLoader` omits preview versions from
 * every non-preview host and `Domains::mount()` refuses the preview apex — so
 * a preview could not leak onto a documentation domain — but nothing created
 * the `domains` row the preview host needs, so `load()` returned §8.9.3's hard
 * 404 for every preview that had ever been opened. The comment in
 * `Domains::mount()` already said "preview mounts are created by
 * {@see PreviewVersions}", which was true of the intention and false of the
 * code. §8.20.5 is what made it visible: a comment posting a preview URL is
 * the first thing that cares whether the URL resolves.
 *
 * The grammar is `HostMatcher`'s, not a second opinion about it:
 * `<project slug>--<version slug>.<preview apex>`, split on the **last**
 * `--`. Deriving it in two places is how the link in a pull-request comment
 * starts disagreeing with the host that serves it.
 */
final readonly class PreviewHosts
{
    /**
     * The installation's preview apex, normalised, or null when unconfigured.
     *
     * Null is a legitimate state, not an error: `DOCUP_PREVIEW_APEX` is
     * optional and an installation that has not set it has no preview
     * hosting. §8.20.5 then posts a status check with no link rather than a
     * link to nowhere, which is why this returns null instead of throwing.
     */
    public static function apex(): ?string
    {
        $apex = config('docup.origins.preview');

        if (! is_string($apex) || $apex === '') {
            return null;
        }

        $host = parse_url($apex, PHP_URL_HOST);

        return HostMatcher::normalise(is_string($host) ? $host : $apex);
    }

    /**
     * The host for one project/version pair, or null when unconfigured.
     *
     * 🛑 Returns null rather than an invalid hostname when the assembled name
     * would not survive `HostMatcher::normalise()` — a label over 63 octets,
     * or a slug carrying a character a hostname may not. A project slug is
     * chosen by a person (§9.1 permits 80 characters in the column) and a
     * version slug is generated from a ref name, so the combination can
     * exceed a DNS label without either half being unreasonable. The caller's
     * answer to null is "this preview has no host", which is honest; the
     * alternative is a `domains` row no resolver will ever match.
     */
    public static function hostFor(string $projectSlug, string $versionSlug): ?string
    {
        $apex = self::apex();

        if ($apex === null || $projectSlug === '' || $versionSlug === '') {
            return null;
        }

        return HostMatcher::normalise($projectSlug.'--'.$versionSlug.'.'.$apex);
    }

    /**
     * Where a reader lands for this preview, or null when it has no host.
     *
     * The path follows §10.5's mount shape, which `CrossReferenceController`
     * assembles for its own 302: the project's `url_prefix`, then the
     * language only under `lang_and_version`, then the version slug unless
     * the project is `single_version`. The preview mount's own `path_prefix`
     * is always empty — {@see self::claim()} writes it that way — so it does
     * not appear here.
     */
    public static function urlFor(Project $project, ProjectVersion $version): ?string
    {
        $host = self::hostFor((string) $project->slug, (string) $version->slug);

        if ($host === null) {
            return null;
        }

        $scheme = $project->getAttribute('versioning_scheme');
        $scheme = is_string($scheme) ? $scheme : 'multi_version';
        $prefix = $project->getAttribute('url_prefix');

        $parts = array_values(array_filter([
            is_string($prefix) ? trim($prefix, '/') : '',
            $scheme === 'lang_and_version' ? (string) $version->language : '',
            $scheme === 'single_version' ? '' : (string) $version->slug,
        ], static fn (string $part): bool => $part !== ''));

        return 'https://'.$host.'/'.($parts === [] ? '' : implode('/', $parts).'/');
    }

    /**
     * Whether this host is free for an organisation to take (§8.10.5).
     *
     * 🛑 A **global** read, deliberately outside tenancy. Project slugs are
     * unique per organisation (`UNIQUE (organisation_id, slug)`), so two
     * tenants may both own a project called `docs`, and both of their pull
     * request 41s want `docs--pr-41` under one shared apex. The question
     * "is this hostname already proven to somebody" has no tenant-scoped
     * answer, and asking it inside a scope would return "free" to the second
     * tenant and hand them a host that serves the first tenant's preview.
     *
     * Raw `DB::table` rather than the model, so no global scope can narrow
     * it by accident; `claimed_host` is §8.10.5's `STORED` generated column,
     * which is NULL for unproven rows.
     *
     * @param  string  $organisationId  raw 16 bytes
     */
    public static function claimable(string $organisationId, string $host): bool
    {
        $owner = DB::table('domains')
            ->whereNotNull('claimed_host')
            ->where('host', $host)
            ->value('organisation_id');

        return $owner === null || $owner === $organisationId;
    }

    /**
     * Provision the host for a preview version.
     *
     * 🛑 **Proven on creation — `active`, `parent_claim`, `verified_at` set
     * — and this is a security property rather than a tidiness one.**
     *
     * The tempting alternative is `pending`, matching `Domains::add()`.
     * `RoutingSnapshotLoader::canServe()` exempts installation-owned kinds
     * from proof, so a pending preview row would serve perfectly well — and
     * §8.10.5's global unique index is carried by `claimed_host`, which is
     * NULL exactly while a row is unproven. So two organisations with the
     * same project slug and the same pull-request number would each hold a
     * servable row for one hostname, nothing would refuse either, and
     * `load()` would serve whichever row the database happened to return
     * first. That is cross-tenant disclosure of unreviewed documentation,
     * arrived at by choosing the weaker of two states for consistency's
     * sake. Proven rows make the collision a database error instead.
     *
     * The proof is real, not asserted for convenience: §8.10.4's
     * `parent_claim` is "the installation owns the apex", and the preview
     * apex is the installation's own (`assertNotReserved()` refuses it to
     * tenants). No DNS record is published because none is needed.
     *
     * @throws PreviewRefused when the hostname is already proven elsewhere
     */
    public function claim(Project $project, ProjectVersion $version): ?Domain
    {
        $host = self::hostFor((string) $project->slug, (string) $version->slug);

        if ($host === null) {
            return null;
        }

        $existing = Domain::query()->where('host', $host)->where('kind', 'preview')->first();

        if ($existing instanceof Domain) {
            // A re-point of a preview that already has its host. Idempotent,
            // because `synchronize` arrives once per push.
            $this->mountOn($existing, $project, $version);

            return $existing;
        }

        $domain = new Domain;

        $domain->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $project->organisation_id,
            'host' => $host,
            'kind' => 'preview',
            'state' => 'active',
            'verification_method' => 'parent_claim',
            'verified_at' => now(),
            'last_checked_at' => now(),
            'verification_token' => Challenge::token(),
        ]);

        try {
            $domain->save();
        } catch (UniqueConstraintViolationException) {
            /*
             * §8.10.5's index did its job. Another organisation owns this
             * hostname, so this preview has nowhere to go and must say so
             * rather than quietly serving from the other tenant's host.
             */
            throw PreviewRefused::hostTaken($host);
        }

        $this->mountOn($domain, $project, $version);

        PermittedHosts::invalidate();

        return $domain;
    }

    /**
     * Give the host back when the pull request closes (§8.20.4).
     *
     * Deleted rather than tombstoned. §8.10's 90-day tombstone protects an
     * operator's own hostname from a squatter during a window in which they
     * might re-add it; a preview host is machine-generated under the
     * installation's apex and is wanted again only if the same pull request
     * reopens, which {@see PreviewVersions::rePoint()} handles by claiming it
     * afresh. A tombstone here would make a reopened pull request
     * unpreviewable for three months.
     *
     * The mount goes with it: `domain_mounts.domain_id` cascades.
     */
    public function release(Project $project, ProjectVersion $version): void
    {
        $host = self::hostFor((string) $project->slug, (string) $version->slug);

        if ($host === null) {
            return;
        }

        $domain = Domain::query()->where('host', $host)->where('kind', 'preview')->first();

        if (! $domain instanceof Domain) {
            return;
        }

        Invalidation::bumpRouting($project->id, 'domain', $project->organisation_id);

        $domain->delete();

        PermittedHosts::invalidate();
    }

    /**
     * Mount the project on its preview host, scoped to the one version.
     *
     * 🛑 `version_scope` is the point of this method. Without it the preview
     * host serves **every** version of the project — `RoutingSnapshotLoader`
     * only filters previews *out* of non-preview hosts, never the reverse —
     * so `docs--pr-41.preview.example.com/en/latest/` would serve production
     * documentation from the preview domain: the same bytes on a host that
     * sends `no-store` and `noindex`, which is a correctness and an SEO
     * problem rather than a disclosure one, but still the opposite of what
     * §8.20.1 describes.
     *
     * 🛑 `serve`, never `canonical`. `domain_mounts_canonical_unique` allows
     * a project exactly one canonical mount and `is_indexable` is generated
     * from `mode = 'canonical'`, so a canonical preview mount would both
     * collide with the project's real canonical host and mark a pull
     * request's documentation indexable.
     */
    private function mountOn(Domain $domain, Project $project, ProjectVersion $version): void
    {
        $mount = DomainMount::query()
            ->where('domain_id', $domain->id)
            ->where('path_prefix', '')
            ->first();

        $attributes = [
            'organisation_id' => $domain->organisation_id,
            'domain_id' => $domain->id,
            'project_id' => $project->id,
            'path_prefix' => '',
            'mode' => 'serve',

            /*
             * `inherit`, so §12's `EffectiveAccess` reads the version's own
             * visibility — which {@see PreviewVersions} copied from the base
             * and never widened. A mount exposure of `public` here would
             * publish a preview of a `members` version to anybody holding
             * the hostname.
             */
            'mount_exposure' => 'inherit',

            /*
             * Encoded here rather than cast on the model, deliberately.
             * `RoutingSnapshotLoader::decodeScope()` reads this column as a
             * raw string out of `DB::table('domain_mounts')` — the serving
             * path does not go through Eloquent — so an `array` cast would
             * apply on the write side only and the two layers would disagree
             * about whether the column holds JSON.
             */
            'version_scope' => json_encode([(string) $version->slug], JSON_THROW_ON_ERROR),
            'position' => 0,
        ];

        if ($mount instanceof DomainMount) {
            $mount->forceFill($attributes)->save();

            return;
        }

        $fresh = new DomainMount;
        $fresh->forceFill(['id' => Uuid::v7()] + $attributes)->save();
    }
}
