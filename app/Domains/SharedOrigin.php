<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Domains;

use App\Access\ComponentCeiling;
use App\Access\ReaderGate;
use App\Access\ReaderPolicies;
use App\Auth\AccessLevel;
use App\Collections\MountExposure;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Serving\ManifestReader;
use App\Serving\RoutingSnapshotLoader;
use App\Unsafe\UnsafeMode;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.10.20: one hostname is one browser origin.
 *
 * > "A hostname carrying more than one domain mount MUST set a derived
 * > `shared_origin` flag requiring one organisation, one authentication
 * > profile and one privacy level across those mounts, forbidding tenant CSS
 * > and JavaScript, and recording an operator acknowledgement. 🛑
 * > Cross-organisation mounts on one hostname MUST NOT be permitted:
 * > everything on one hostname shares one browser origin."
 *
 * The browser does not know about path prefixes. Two projects at
 * `/alpha/` and `/beta/` on one hostname share cookies, `localStorage`,
 * `Clear-Site-Data`, service-worker scope and the whole same-origin policy —
 * so documentation served at one can read and overwrite the other's state.
 * That is tolerable inside one organisation, which is a trust boundary its
 * members already share, and it is not tolerable across two.
 *
 * 🛑 **Enforced on every write that can give a hostname a second mount**,
 * through {@see self::admit()} inside the transaction that wrote it: one
 * organisation, one privacy level, and §8.1.5's single-origin refusal. There
 * are two such writers and both call it: {@see Domains::mount()}, and
 * `Collections::attach()`, whose member is a mount on its parent's hostname
 * (§8.10.1). `PreviewHosts` writes the one mount a preview host carries, and
 * {@see Domains::mount()} refuses any other mount there.
 *
 * 🛑 **Not yet enforced**, stated so nobody reads it in: one authentication
 * profile, because nothing writes `domain_mounts.auth_profile_id`, so every
 * mount carries the installation's default and there is no second profile to
 * refuse. The operator acknowledgement is recorded with the flag (RM-226),
 * and the tenant CSS and JavaScript ban holds because DocUp has neither; see
 * the note above {@see self::record()}.
 *
 * The flag itself is derived from the mount count and maintained here,
 * because MySQL cannot generate a column from another table's row count.
 */
final class SharedOrigin
{
    /**
     * 🛑 Take the hostname's row lock: the first statement of a transaction
     * that adds a mount to it or removes one.
     *
     * {@see self::admit()} compares every mount on the hostname, so two
     * transactions that each add one would each compare a set lacking the
     * other's. A public project and a restricted one mounted on one empty
     * hostname in the same second would both pass. The lock makes the second
     * wait until the first has committed.
     *
     * 🛑 Before the INSERT or DELETE, never after it. Inserting a mount takes
     * a shared lock on this row for the foreign-key check, so two
     * transactions that inserted first and asked for this lock second would
     * each wait for the other's shared lock. A removal that deleted first
     * would hold the deleted row that a concurrent admit() reads, and then
     * wait for this lock, which that admit()'s transaction holds. Either is a
     * deadlock, which MySQL ends by failing one transaction with an error
     * rather than a refusal.
     */
    public static function lock(Domain $domain): void
    {
        DB::table('domains')->where('id', $domain->id)->lockForUpdate()->value('id');
    }

    /**
     * 🛑 Admit a hostname whose mount set has just grown, or refuse it.
     *
     * Called inside the transaction that wrote the new mount, after the write
     * and before its audit entry. A refusal therefore rolls the mount back
     * with it: checked after the save and outside any transaction, a refused
     * mount would stay in the table with no audit entry and no routing bump,
     * and be served once the hostname's snapshot was next built (L-09).
     *
     * @throws DomainRefused
     */
    public static function admit(Domain $domain): void
    {
        /*
         * A locking read, so the set includes a mount another transaction
         * committed while this one waited on {@see self::lock()}. A plain read
         * would see the snapshot this transaction began with.
         */
        /** @var list<DomainMount> $mounts */
        $mounts = array_values(
            DomainMount::query()->where('domain_id', $domain->id)->sharedLock()->get()->all(),
        );

        $shared = count($mounts) > 1;

        if ($shared) {
            self::assertSharedOriginsEnabled($domain);
            self::assertOneOrganisation($domain, $mounts);
            self::assertOnePrivacyLevel($domain, $mounts);
        }

        self::assertPassthroughStaysPublic($domain);
        self::record($domain, $shared);
    }

    /**
     * Re-derive the flag after a hostname's mount set has shrunk, inside the
     * transaction that shrank it and after {@see self::lock()}.
     *
     * 🛑 Never refuses. Removing a mount can only move a hostname towards one
     * organisation and one privacy level. Refusing a removal because the
     * mounts left behind already disagree would keep on the hostname the
     * mount an operator is trying to take off it.
     */
    public static function reconcile(Domain $domain): void
    {
        // A locking read, for the reason admit() gives.
        $count = DomainMount::query()->where('domain_id', $domain->id)->sharedLock()->count();

        self::record($domain, $count > 1);
    }

    /**
     * 🛑 Re-ask §8.10.20's one-privacy-level rule of every shared hostname this
     * project is mounted on, after a write that changed what the project
     * serves and inside that write's transaction (RM-229).
     *
     * {@see self::admit()} asks when a mount is added. But a hostname's
     * privacy level also moves when nothing about its mounts does: a project
     * or a version changes visibility, or a reader policy is created or edited
     * (§8.12.19's zero-rule policy turns every anonymous reader away). Asked
     * only at mount time, two projects mounted together while both public
     * could be split by either one going restricted, and the restricted one's
     * pages would then be readable by the public one's script (§14).
     *
     * Called after the write and after its epoch bump, so the kernel sees the
     * new state, and a refusal rolls the write back with it. The policy is read
     * uncached for that reason ({@see ReaderPolicies::forProject()}).
     *
     * The hostname's row lock is taken first, as {@see self::lock()} requires,
     * so a mount being added concurrently is either seen here or waits and
     * sees this write. Mounts are read with a shared lock for the same reason.
     *
     * A version created by discovery is not refused here: refusing it would
     * fail a build for a state an operator did not ask for. `docup:doctor`
     * reports such a hostname instead, through {@see self::mismatch()}.
     *
     * @param  string  $projectId  raw 16 bytes
     *
     * @throws DomainRefused
     */
    public static function recheck(string $projectId): void
    {
        /*
         * Without §8.2.1's scope, deliberately: the policy writes this guards
         * run on `DB::table` with no organisation declared (the serving path
         * has none to declare), and the scope would throw there. The project
         * id bounds the search to this project's hostnames, and admit() has
         * already confined each of those to one organisation.
         */
        $shared = Domain::query()
            ->withoutGlobalScopes()
            ->whereIn('id', DB::table('domain_mounts')->where('project_id', $projectId)->select('domain_id'))
            ->where('shared_origin', true)
            ->get();

        /*
         * No "more than one mount" short-cut: every hostname found carries this
         * project's mount, and a single mount is one privacy level, which the
         * check answers for itself in one query.
         */
        foreach ($shared as $domain) {
            self::lock($domain);

            self::assertOnePrivacyLevel(
                $domain,
                DomainMount::query()->withoutGlobalScopes()->where('domain_id', $domain->id)->sharedLock()->get()->all(),
            );
        }

        // RM-749: a passthrough hostname this project is on, shared or not.
        $passthrough = Domain::query()
            ->withoutGlobalScopes()
            ->whereIn('id', DB::table('domain_mounts')->where('project_id', $projectId)->select('domain_id'))
            ->where('tls_mode', 'passthrough')
            ->get();

        foreach ($passthrough as $domain) {
            self::lock($domain);
            self::assertPassthroughStaysPublic($domain);
        }
    }

    /**
     * 🛑 §8.10.21 (RM-749): a passthrough hostname serves only what every
     * reader may read, asked after the write that might have changed it.
     *
     * @throws DomainRefused
     */
    private static function assertPassthroughStaysPublic(Domain $domain): void
    {
        if ($domain->tls_mode !== 'passthrough') {
            return;
        }

        $offenders = self::projectsRefusingAnonymousReaders($domain);

        if ($offenders !== []) {
            throw DomainRefused::of(
                DomainRejection::PassthroughNotPublic,
                $domain->host.' passes TLS through and would serve '.implode(', ', $offenders).', which is not public',
            );
        }
    }

    /**
     * Why a shared hostname serves more than one privacy level, or null when
     * it serves one: the question {@see self::admit()} refuses on, asked of
     * what is stored now, for `docup:doctor` (RM-229).
     *
     * Rows stored before the rule was enforced, and versions that discovery
     * created on a shared hostname, are the states this exists to find.
     *
     * Ask it only of a hostname flagged `shared_origin`, as doctor does. One
     * project whose versions differ is not a shared-origin question, and on
     * an unshared hostname this would report it as one.
     */
    public static function mismatch(Domain $domain): ?string
    {
        try {
            self::assertOnePrivacyLevel($domain, DomainMount::query()->where('domain_id', $domain->id)->get()->all());
        } catch (DomainRefused $mixed) {
            // The same text as the message, built from what the refusal
            // carries. A thrown message is input to Psalm's taint run, and
            // this one reached a notification's HTML (taint-triage.md, *Fixed*).
            // Both refusals in assertOnePrivacyLevel() name the hostname, so
            // the detail is never empty here.
            return $mixed->identifier().': '.$mixed->detail;
        }

        return null;
    }

    /**
     * Whether the stored flag matches the derivation, for the test that keeps
     * every write path honest.
     */
    public static function isConsistent(Domain $domain): bool
    {
        $count = DomainMount::query()->where('domain_id', $domain->id)->count();

        return $domain->shared_origin === ($count > 1);
    }

    /*
     * 🛑 §8.10.20 also forbids tenant CSS and JavaScript on a shared origin.
     * DocUp has neither: §8.8.9's custom CSS was not built (recorded in place,
     * RM-144) and there is no tenant script at all, so the ban holds by their
     * absence. A `permitsTenantAssets()` gate stood here with no caller until
     * RM-226, which read as enforcement where there was nothing to enforce.
     * Whoever adds either feature gates it on `Domain::$shared_origin`, and
     * a project's CSS on a page beside another project's documentation is why.
     */

    /**
     * The flag, written when the stored row disagrees with the derivation.
     *
     * Compared with the row, not with the caller's copy of it. A `Domain`
     * loaded before another request changed the hostname's mounts holds the
     * flag as it was then: a write skipped because that copy already agreed
     * would leave the row wrong, and {@see HstsPolicy} refuses
     * `includeSubDomains` on the row's word. Read under the lock the writer
     * took, so the value is the latest committed one even in a transaction
     * whose snapshot is older, such as an import's.
     *
     * 🛑 §8.10.20's operator acknowledgement is written with the flag
     * (RM-226): stamped by the operator's mount that makes the hostname
     * shared, and cleared when it stops being shared, so a hostname shared
     * again is acknowledged again. It is recorded rather than prompted for,
     * because the question is whether it is written down that somebody
     * shared the origin, and the mount that does it is that somebody's act.
     * `docup:doctor` names a shared hostname with no acknowledgement, which
     * is the state worth noticing, as a row shared before RM-226 is.
     */
    private static function record(Domain $domain, bool $shared): void
    {
        $stored = (bool) DB::table('domains')->where('id', $domain->id)->lockForUpdate()->value('shared_origin');

        if ($stored !== $shared) {
            $acknowledged = $shared ? now() : null;

            $domain->newModelQuery()->whereKey($domain->id)->update([
                'shared_origin' => $shared,
                'shared_origin_acknowledged_at' => $acknowledged,
            ]);

            $domain->forceFill(['shared_origin_acknowledged_at' => $acknowledged])
                ->syncOriginalAttribute('shared_origin_acknowledged_at');
        }

        $domain->forceFill(['shared_origin' => $shared])->syncOriginalAttribute('shared_origin');
    }

    /**
     * 🛑 §8.1.5's "disable shared-origin domain mounts" (A-01).
     *
     * Here rather than in {@see Domains::mount()}, because a collection member
     * is a second mount on its parent's hostname too, and that path does not
     * go through it.
     *
     * @throws DomainRefused
     */
    private static function assertSharedOriginsEnabled(Domain $domain): void
    {
        if (UnsafeMode::SingleOrigin->isOn()) {
            throw DomainRefused::of(
                DomainRejection::SharedOriginDisabled,
                "{$domain->host} already carries a mount, and DOCUP_UNSAFE_SINGLE_ORIGIN disables shared-origin mounts (§8.1.5)",
            );
        }
    }

    /**
     * @param  list<DomainMount>  $mounts
     *
     * @throws DomainRefused
     */
    private static function assertOneOrganisation(Domain $domain, array $mounts): void
    {
        $organisations = DB::table('projects')
            ->whereIn('id', self::projectIdsOf($mounts))
            ->distinct()
            ->pluck('organisation_id');

        if ($organisations->count() > 1) {
            throw DomainRefused::of(
                DomainRejection::SharedOriginCrossTenant,
                $domain->host.' would carry mounts from '.$organisations->count().' organisations',
            );
        }
    }

    /**
     * 🛑 §8.10.20's "one privacy level across those mounts", compared on what
     * a reader without credentials actually gets (L-09).
     *
     * Not the stored `mount_exposure` strings, whose default is `inherit`: a
     * public project and a restricted one, both mounted with the default,
     * would compare equal, and that pair is exactly what
     * the rule exists to refuse: built documentation is attacker-controlled
     * script (§14), so on one origin the public project's pages can fetch the
     * restricted project's pages in a signed-in reader's browser and send
     * them anywhere.
     *
     * Two answers per mount, each from code that already gives it, so that
     * this class holds no copy of the access lattice:
     *
     * - the level the mount serves at: the project's visibility narrowed by
     *   the mount's exposure, `inherit` resolved, by
     *   {@see MountExposure::effective()}, the function the collection index
     *   already asks the same question with; and
     * - 🛑 whether a reader with no credential is admitted to each version the
     *   mount can serve, asked of §12.3's one function through
     *   {@see ReaderGate::anonymousMayRead()}. Only the kernel can answer
     *   this, because the columns are two of its inputs and not its answer: a
     *   reader policy turns anonymous readers away from a project whose
     *   column says `public` (§8.12.19's zero-rule policy does), and a
     *   version's own visibility is a separate conjunct.
     *
     * The hostname has one privacy level when every mount resolves to one
     * level and every version on it gives that reader one answer. The levels
     * are compared first because they cost one query, and the kernel is asked
     * only about a hostname whose columns already agree.
     *
     * @param  array<int, DomainMount>  $mounts
     *
     * @throws DomainRefused
     */
    private static function assertOnePrivacyLevel(Domain $domain, array $mounts): void
    {
        $projects = self::projectsOf($mounts);

        /** @var array<string, true> $levels */
        $levels = [];

        $paired = [];

        foreach ($mounts as $mount) {
            $project = $projects[$mount->project_id] ?? null;

            if ($project === null) {
                /*
                 * A mount whose project row cannot be read has no level this
                 * check can compare. Refused rather than skipped, because
                 * skipping is the direction in which an unreadable row lets a
                 * second privacy level onto the origin.
                 */
                throw DomainRefused::of(
                    DomainRejection::SharedOriginExposureMismatch,
                    $domain->host.' carries a mount whose project cannot be read',
                );
            }

            /*
             * `restricted` for a value the lattice does not know: the
             * strongest level, the same fail-closed reading
             * {@see ReaderGate::anonymousMayRead()} gives a stored string.
             */
            $visibility = AccessLevel::tryFrom($project['visibility']) ?? AccessLevel::Restricted;

            $levels[MountExposure::effective($visibility, $mount->mount_exposure)->value] = true;

            $paired[] = [$mount, $project];
        }

        if (count($levels) > 1) {
            throw DomainRefused::of(
                DomainRejection::SharedOriginExposureMismatch,
                $domain->host.' mixes '.implode(' and ', array_keys($levels)),
            );
        }

        $gate = app(ReaderGate::class);
        $manifests = app(ManifestReader::class);

        /** @var array<string, true> $answers */
        $answers = [];

        foreach ($paired as [$mount, $project]) {
            foreach (self::versionsServedBy($domain, $mount) as $version) {
                foreach (self::ceilingsOf($manifests, $version) as $ceiling) {
                    $admitted = $gate->anonymousMayRead(
                        projectId: $mount->project_id,
                        projectVisibility: $project['visibility'],
                        versionVisibility: $version->visibility,
                        mountExposure: $mount->mount_exposure,
                        versionSlug: $version->slug,
                        authzEpoch: $project['authz_epoch'],
                        /*
                         * 🛑 The version root's ceiling, as the flyout and the
                         * sitemap ask it (B-02): a reader refused at the root by
                         * a restricted primary component is refused, whatever the
                         * version's own visibility says, and comparing without it
                         * would call that version public. `none()` for a version
                         * that has never published, because nothing answers there.
                         */
                        componentCeiling: $ceiling,
                        language: $version->language,
                        /*
                         * 🛑 Uncached, always. admit() and recheck() both ask from
                         * inside a write that may still roll back, and a rolled-back
                         * epoch is reused by the next real bump, so an answer cached
                         * here would be served under that future epoch (RM-229).
                         * doctor's read is rare enough not to need the cache.
                         */
                        uncommitted: true,
                    );

                    $answers[$admitted ? 'admitted' : 'refused'] = true;

                    if (count($answers) > 1) {
                        throw DomainRefused::of(
                            DomainRejection::SharedOriginExposureMismatch,
                            $domain->host.' would admit a reader with no credential to some of its documentation and not to the rest',
                        );
                    }
                }
            }
        }
    }

    /**
     * Every distinct component ceiling a version serves under (RM-600).
     *
     * 🛑 Each, not only the root's. Asked about the path '' alone, a public
     * project with a members-only component at `/internal` looked public, so
     * a second public project could share its hostname, and a script from
     * that project's repository could read the members' pages same-origin in
     * a signed-in reader's browser. `none()` for a version that has never
     * published, because nothing answers there.
     *
     * @param  object{published_manifest_id: mixed}  $version  a row from versionsServedBy()
     * @return list<ComponentCeiling>
     */
    private static function ceilingsOf(ManifestReader $manifests, object $version): array
    {
        $manifestId = is_string($version->published_manifest_id) ? $version->published_manifest_id : null;

        if ($manifestId === null) {
            // The reader's own answer for a version with nothing published, as before.
            return [$manifests->ceilingForPath(null, '')];
        }

        $levels = [];

        foreach ($manifests->mounts($manifestId) as $mount) {
            $levels[$mount['min_access']] = true;
        }

        $ceilings = [$manifests->ceilingForPath($manifestId, '')];

        foreach (array_keys($levels) as $level) {
            $ceilings[] = ComponentCeiling::of(AccessLevel::tryFrom((string) $level) ?? AccessLevel::Restricted);
        }

        return $ceilings;
    }

    /**
     * 🛑 The projects on this hostname that refuse a reader with no
     * credential somewhere, asked as {@see self::assertOnePrivacyLevel()}
     * asks (RM-236 P40-F26).
     *
     * §8.10.21's `passthrough` hands every response to a device outside the
     * installation, so it is safe only where every byte the hostname can
     * serve is one an anonymous reader may read. The `visibility` column is
     * one input to that answer, not the answer.
     *
     * - A version can be narrower than its project.
     * - A mount's exposure can narrow both.
     * - A reader policy can turn anonymous readers away from a project the
     *   column calls public (§8.12.19's zero-rule policy).
     * - A restricted primary component refuses at the version root.
     *
     * Each of these would put a signed-in reader's page in a shared cache.
     *
     * A project whose row cannot be read counts as refusing, which is the
     * direction that cannot let a private byte through.
     *
     * @return list<string> the slugs of the refusing projects, in no particular order
     */
    public static function projectsRefusingAnonymousReaders(Domain $domain): array
    {
        /** @var list<DomainMount> $mounts */
        $mounts = DomainMount::query()->where('domain_id', $domain->id)->get()->all();

        if ($mounts === []) {
            return [];
        }

        $projects = self::projectsOf($mounts);
        $gate = app(ReaderGate::class);
        $manifests = app(ManifestReader::class);

        /** @var array<string, true> $refusing */
        $refusing = [];

        foreach ($mounts as $mount) {
            $project = $projects[$mount->project_id] ?? null;
            $visibility = $project === null
                ? AccessLevel::Restricted
                : (AccessLevel::tryFrom($project['visibility']) ?? AccessLevel::Restricted);

            if ($project === null || MountExposure::effective($visibility, $mount->mount_exposure) !== AccessLevel::Public) {
                $refusing[$mount->project_id] = true;

                continue;
            }

            foreach (self::versionsServedBy($domain, $mount) as $version) {
                foreach (self::ceilingsOf($manifests, $version) as $ceiling) {
                    $admitted = $gate->anonymousMayRead(
                        projectId: $mount->project_id,
                        projectVisibility: $project['visibility'],
                        versionVisibility: $version->visibility,
                        mountExposure: $mount->mount_exposure,
                        versionSlug: $version->slug,
                        authzEpoch: $project['authz_epoch'],
                        componentCeiling: $ceiling,
                        language: $version->language,
                    );

                    if (! $admitted) {
                        $refusing[$mount->project_id] = true;

                        break 2;
                    }
                }
            }
        }

        if ($refusing === []) {
            return [];
        }

        $slugs = [];

        foreach (DB::table('projects')->whereIn('id', array_keys($refusing))->get(['id', 'slug']) as $row) {
            $slugs[(string) $row->id] = (string) $row->slug;
        }

        $names = [];

        foreach (array_keys($refusing) as $projectId) {
            /*
             * A refusing project whose row has gone still refuses, so it is
             * named by its key, in hex because the key is binary, rather than
             * dropped from the list.
             */
            $names[] = $slugs[(string) $projectId] ?? bin2hex((string) $projectId);
        }

        return $names;
    }

    /**
     * Each mounted project's visibility and authorisation epoch.
     *
     * Read from the table, as {@see self::assertOneOrganisation()} reads the
     * same rows: by the time this runs every mounted project is in one
     * organisation. The epoch is what keys the reader-policy cache the kernel
     * consults.
     *
     * @param  array<int, DomainMount>  $mounts
     * @return array<string, array{visibility: string, authz_epoch: int}>
     */
    private static function projectsOf(array $mounts): array
    {
        /** @var list<object{id: string, visibility: string, authz_epoch: int|string}> $rows */
        $rows = DB::table('projects')
            ->whereIn('id', self::projectIdsOf($mounts))
            ->get(['id', 'visibility', 'authz_epoch'])
            ->all();

        $projects = [];

        foreach ($rows as $row) {
            $projects[$row->id] = [
                'visibility' => $row->visibility,
                'authz_epoch' => (int) $row->authz_epoch,
            ];
        }

        return $projects;
    }

    /**
     * Every version this mount can put on the hostname.
     *
     * The mount's `version_scope` when it has one, and never a preview on a
     * host that is not a preview host, which is the containment
     * {@see RoutingSnapshotLoader} applies. Inactive and unpublished versions
     * are included: either can be served later without a mount being
     * written, and no check would run then.
     *
     * @return list<object{slug: string, language: string, visibility: string, published_manifest_id: string|null}>
     */
    private static function versionsServedBy(Domain $domain, DomainMount $mount): array
    {
        $query = DB::table('project_versions')
            ->where('project_id', $mount->project_id)
            ->whereNull('deleted_at');

        if ($domain->kind !== 'preview') {
            $query->where('kind', '!=', 'preview');
        }

        $scope = self::scopeOf($mount);

        if ($scope !== null) {
            $query->whereIn('slug', $scope);
        }

        /** @var list<object{slug: string, language: string, visibility: string, published_manifest_id: string|null}> $versions */
        $versions = $query->get(['slug', 'language', 'visibility', 'published_manifest_id'])->all();

        return $versions;
    }

    /**
     * §10.5's `version_scope` as a list of slugs, or null for every version.
     *
     * A value that does not decode to a list of slugs is read as "every
     * version": more versions compared is the direction that cannot let a
     * second privacy level through.
     *
     * @return list<string>|null
     */
    private static function scopeOf(DomainMount $mount): ?array
    {
        if ($mount->version_scope === null || $mount->version_scope === '') {
            return null;
        }

        $decoded = json_decode($mount->version_scope, true);

        if (! is_array($decoded)) {
            return null;
        }

        $slugs = [];

        foreach ($decoded as $slug) {
            if (is_string($slug)) {
                $slugs[] = $slug;
            }
        }

        return $slugs === [] ? null : $slugs;
    }

    /**
     * @param  array<int, DomainMount>  $mounts
     * @return list<string>
     */
    private static function projectIdsOf(array $mounts): array
    {
        return array_values(array_unique(array_map(
            static fn (DomainMount $mount): string => $mount->project_id,
            $mounts,
        )));
    }
}
