<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Readers;

use App\Auth\OrganisationContext;
use App\Knowledge\MarkdownAddress;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Serving\ManifestReader;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\VersionUrl;
use App\Versions\VersioningScheme;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 🛑 §8.12.22's containment proof: the plan and the verdict.
 *
 * > "The system MUST ship automated proof of its own containment: a boot-time
 * > **and** CI check that fetches a known-private asset through the real edge
 * > with no credentials and **fails on any 200**."
 *
 * ## 🛑 Why this class does not make the request
 *
 * The requirement says "through the real edge", which means an HTTP request
 * leaving the application and coming back through the proxy. PHP cannot make
 * that request here: §8.3.9 routes "every outbound request derived from
 * user-supplied configuration" through the one `HardenedEgressClient`, and that
 * client denies private and loopback addresses by design — which is every
 * address the edge has. The architecture test enforcing it allows exactly one
 * exemption and says in as many words that "an allowlist that grows by one
 * legitimate case per phase stops being a gate".
 *
 * So the division is: this class answers **what to probe** and stores **what
 * happened**, and `deploy/containment-self-test.sh` does the fetching with
 * `curl`. The script is what §8.12.22 means by the system shipping the check,
 * and both halves of that sentence run it: compose.yaml's one-shot
 * `containment` service on every start of the stack, through the app
 * container's own edge, and CI against both edge drivers (C-06).
 * `App\Http\Controllers\Health\SelfTestController` reports the verdict at §8.1.10's
 * `/_/health/self-test`, and `docup:doctor` fails on a missing or failed one.
 *
 * ## 🛑 Why a missing verdict is not a pass
 *
 * Same argument §8.5.12's sandbox verdict makes: "No verdict means no runner
 * has started since this spool existed, so nothing has checked the sandbox —
 * which is the same operational fact as a failure". An installation with no
 * non-public project has nothing to probe and says `not_applicable`; one that
 * has something to probe and no verdict says `never_run`, and the health
 * endpoint is 503 for it.
 */
final readonly class Containment
{
    /**
     * Where the verdict lives.
     *
     * 🛑 A file rather than the cache. A verdict that a `cache:clear` erases
     * would make the health endpoint report `never_run` after an ordinary
     * deploy step, and an operator who sees that twice stops reading it.
     */
    private const string VERDICT_PATH = 'containment-self-test.json';

    /** A component key as the router accepts it (`routes/docs.php`). */
    private const string COMPONENT_KEY = '/^[a-z0-9][a-z0-9._-]{0,99}$/';

    /** A build identifier as `/_/provenance/{build}` accepts it. */
    private const string BUILD_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** §8.7.21's composition document, which names every component a host serves. */
    private const string COMPOSITION = '/_/composition';

    /**
     * §8.24.16's Markdown of the probed page: the segments §7.3's path is
     * built from, of which there may be none (`single_version` at a root).
     */
    private const string MARKDOWN_PROBE = '#^/_/md/([a-z0-9][a-z0-9._-]{0,99}/){0,8}$#';

    /** §8.24.17's TDMRep file, which answers for every project on its host. */
    private const string TDMREP = '/.well-known/tdmrep.json';

    /** §8.11.6's four files, at the root of the mount being probed. */
    private const array GENERATED = ['/robots.txt', '/sitemap.xml', '/llms.txt', '/llms-full.txt'];

    /**
     * @param  OrganisationContext  $context  the probe picks its asset from every
     *                                        organisation's mounts
     * @param  ManifestReader  $manifests  where a private asset's path is found
     */
    public function __construct(
        private OrganisationContext $context,
        private ManifestReader $manifests,
    ) {}

    /**
     * A known-private asset to probe: its host and its path.
     *
     * 🛑 **Chosen by the application, not configured.** An operator-supplied
     * host would be one they could point at a public project by mistake, and
     * the check would then pass forever while proving nothing. The query asks
     * for what §8.12.22 needs: a project the lattice should refuse an anonymous
     * reader, with a published version, on a host the edge actually serves.
     *
     * Returns null when the installation has nothing private published — a
     * fresh install, or one that serves only public documentation. That is
     * reported as `not_applicable` rather than as a pass.
     *
     * `probes` are the same asset's derived surfaces, {@see self::derivedProbes()}.
     *
     * @return array{host: string, path: string, probes: list<string>}|null
     */
    public function plan(): ?array
    {
        [$row] = $this->candidate();

        if ($row === null) {
            return null;
        }

        return $this->planFor($row);
    }

    /**
     * The first private version the edge actually serves, and whether any
     * private version exists at all.
     *
     * 🛑 Walked, not taken from the first row (RM-492). The oldest project's
     * first mount could be a custom domain still waiting for its DNS, or the
     * row could be a version that was deactivated, a redirect mount, or a
     * version outside the mount's scope. Taking it and stopping reported
     * "nothing private is published" while every other private project was
     * live, or probed a page nobody is served, which passes for the wrong
     * reason (§8.12.22 as amended by RM-407).
     *
     * @return array{0: \stdClass|null, 1: bool}
     */
    private function candidate(): array
    {
        /*
         * 🛑 Across every organisation. The probe is the installation's own
         * assertion about itself and there is no tenant making it; the only
         * thing taken from the row is a hostname and a version slug, both of
         * which the edge already serves publicly as URLs.
         */
        /** @var list<\stdClass> $rows */
        $rows = $this->context->acrossAllOrganisations(static fn (): array => DB::table('domain_mounts')
            ->join('domains', 'domains.id', '=', 'domain_mounts.domain_id')
            ->join('projects', 'projects.id', '=', 'domain_mounts.project_id')
            ->join('project_versions', 'project_versions.project_id', '=', 'projects.id')
            ->whereNull('projects.deleted_at')
            ->whereNotNull('project_versions.published_manifest_id')
            // RM-492: only what serving serves (SnapshotVersion::isServable()).
            ->where('project_versions.active', true)
            ->where('project_versions.published', true)
            ->whereNull('project_versions.deleted_at')
            ->where('domain_mounts.mode', '!=', 'redirect')
            /*
             * 🛑 Either axis being non-public is enough, because §12.3's
             * intersection takes the **maximum**: a public project with a
             * `members` version is just as private at that URL as a private
             * project, and an installation whose only private thing is a
             * version must still be probed.
             */
            ->where(function ($query): void {
                $query->where('projects.visibility', '!=', 'public')
                    ->orWhere('project_versions.visibility', '!=', 'public');
            })
            ->where('domain_mounts.path_prefix', '')
            /*
             * 🛑 Only a version that has an address (§8.6.9, RM-407). Under
             * `single_version` that is the default one; a probe for another
             * would be a probe of the default, which may be public.
             */
            ->where(function ($query): void {
                $single = VersioningScheme::SingleVersion->value;

                $query->where('domain_mounts.versioning_scheme_override', '!=', $single)
                    ->orWhere(static function ($query) use ($single): void {
                        $query->whereNull('domain_mounts.versioning_scheme_override')
                            ->where('projects.versioning_scheme', '!=', $single);
                    })
                    ->orWhereColumn('projects.default_version_id', 'project_versions.id');
            })
            // A stable order: two mounts of one project share its created_at.
            ->orderBy('projects.created_at')
            ->orderBy('projects.id')
            ->orderBy('domain_mounts.id')
            ->orderBy('project_versions.id')
            ->limit(500)
            ->get([
                'domain_mounts.version_scope',
                'domains.id as domain_id',
                'domains.host',
                'domains.kind',
                'domains.state',
                'domains.verified_at',
                'domain_mounts.versioning_scheme_override',
                'projects.versioning_scheme',
                'projects.url_prefix',
                'project_versions.slug as version_slug',
                'project_versions.language',
                'project_versions.published_manifest_id',
                'projects.visibility as project_visibility',
                'projects.default_version_id',
                'project_versions.id as version_id',
            ])->all());

        foreach ($rows as $row) {
            if (! is_string($row->host)) {
                continue;
            }

            /*
             * 🛑 §8.10.6's predicate, through the resolver's own copy of it. A
             * host the edge will not serve cannot prove containment: it answers
             * §8.9.3's hard 404 for *every* request, so the probe would pass
             * for the wrong reason and keep passing after the containment broke.
             */
            $servable = RoutingSnapshotLoader::canServe(
                is_string($row->kind) ? $row->kind : '',
                is_string($row->state) ? $row->state : '',
                is_string($row->verified_at) ? $row->verified_at : null,
            );

            if ($servable && self::inScope($row->version_scope, is_string($row->version_slug) ? $row->version_slug : '')) {
                return [$row, true];
            }
        }

        return [null, $rows !== []];
    }

    /** Whether a mount's `version_scope` exposes the version, as SnapshotMount::exposes() reads it. */
    private static function inScope(mixed $raw, string $slug): bool
    {
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $slugs = is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];

        return $slugs === [] || in_array($slug, $slugs, true);
    }

    /**
     * The probe for one served private version.
     *
     * @return array{host: string, path: string, probes: list<string>}
     */
    private function planFor(\stdClass $row): array
    {
        $language = is_string($row->language) && $row->language !== '' ? $row->language : 'en';
        $slug = is_string($row->version_slug) && $row->version_slug !== '' ? $row->version_slug : 'latest';

        /*
         * RM-335: `/_/x/` carries no version and answers from the project's
         * DEFAULT version (CrossReferenceController). Under a public project
         * whose private version is not the default, a 200 there is the public
         * default's map, correct to serve, and probing it failed zeus for
         * a leak that was not there. It belongs to this asset only when the
         * whole project is private or this version is the default.
         */
        $versionless = $row->project_visibility !== 'public'
            || (is_string($row->default_version_id) && $row->default_version_id === $row->version_id);

        $probes = is_string($row->published_manifest_id)
            ? $this->derivedProbes($row->published_manifest_id, $versionless)
            : [];

        /*
         * 🛑 The address the resolver serves it at, by the scheme in force
         * (RM-407). Written as `/{lang}/{version}/` for every project, this
         * named a page that `/{version}/` and `/` projects never serve, and
         * the self-test passed there whatever the edge did.
         */
        $path = VersionUrl::path(
            pathPrefix: '',
            urlPrefix: is_string($row->url_prefix) ? $row->url_prefix : '',
            scheme: VersioningScheme::of(match (true) {
                is_string($row->versioning_scheme_override) => $row->versioning_scheme_override,
                is_string($row->versioning_scheme) => $row->versioning_scheme,
                default => null,
            })->value,
            language: $language,
            slug: $slug,
        );

        /*
         * 🛑 §8.24.16: "§8.12.22's containment self-test MUST also fetch a
         * known-private page's `/_/md/` with no credentials and fail on any
         * 200." The same page, through the Markdown surface, which is
         * "authorised exactly as the page", so at the page's own address: under
         * another scheme `/_/md/{lang}/{version}/` is a 404 to everybody.
         * Checked against the path's character classes before it is printed, for the reason
         * {@see self::derivedProbes()} gives.
         */
        $markdown = MarkdownAddress::for($path);

        if (preg_match(self::MARKDOWN_PROBE, $markdown) === 1) {
            $probes[] = $markdown;
        }

        if ($row->project_visibility !== 'public' && is_string($row->domain_id) && $this->aloneOnItsHost($row->domain_id)) {
            $probes[] = self::COMPOSITION;
            // RM-401: one file for the whole host, so it is this project's
            // disclosure on the same condition as the composition.
            $probes[] = self::TDMREP;
        }

        /*
         * 🛑 The generated files, when the whole project is private (RM-390).
         * Nothing on its mount is public then, so they have to be absent: a
         * 200 from any of them names the project, or says that one is here. A
         * public project with one private version is right to serve them, so
         * they are left out of its plan.
         */
        if ($row->project_visibility !== 'public') {
            $probes = [...$probes, ...self::GENERATED];
        }

        return [
            'host' => $row->host,
            'path' => $path,
            'probes' => $probes,
        ];
    }

    /**
     * 🛑 Whether the chosen project is the only thing its host mounts, which is
     * when `/_/composition` can be probed (RM-254).
     *
     * The composition lists every version on the host that an anonymous reader
     * may read, so a 200 from it is a leak only where there is nothing such a
     * reader may read. That holds for a project whose own visibility refuses
     * them, §12.3's maximum making every version of it private, and only when
     * no other mount shares the host. The plan also picks a public project
     * with one private version, whose composition is right to list the rest;
     * "fails on any 200" cannot be the test there, so the probe is left out.
     *
     * @param  string  $domainId  raw 16 bytes
     */
    private function aloneOnItsHost(string $domainId): bool
    {
        return $this->context->acrossAllOrganisations(
            static fn (): int => DB::table('domain_mounts')->where('domain_id', $domainId)->count(),
        ) === 1;
    }

    /**
     * 🛑 The same private version's derived surfaces, each of which must also
     * be refused with no credentials (S1-11, S1-12).
     *
     * Three paths under `/_/` — the inventory, the cross-reference map and
     * the provenance document — could answer for a private project with no
     * decision while the document path is refused, and a probe of the
     * document alone would pass beside them. So the plan names one path of
     * each:
     *
     * - `/_/x/{component}/_xref.json`, the cross-reference map (S1-11);
     * - `/_/x/{component}/objects.inv`, when a component has an inventory;
     * - `/_/provenance/{build}` for the primary mount's build (S1-12).
     *
     * {@see self::plan()} adds `/_/composition` and the generated files at the
     * mount root where a 200 from them would be a leak, which depends on the
     * project and its host rather than on the manifest.
     *
     * Every value is checked against the router's own pattern before it is
     * printed. The script word-splits the plan, and a value it did not expect
     * must not become a second argument to `curl`.
     *
     * @param  string  $manifestId  raw 16 bytes
     * @param  bool  $versionless  whether `/_/x/` answers from this version, so its
     *                             map and inventory are this asset's (RM-335)
     * @return list<string>
     */
    public function derivedProbes(string $manifestId, bool $versionless = true): array
    {
        $map = $this->manifests->crossReferences($manifestId);
        $probes = [];
        $mapProbed = false;
        $inventoryProbed = false;

        foreach ($versionless ? $map : [] as $key => $entry) {
            if (preg_match(self::COMPONENT_KEY, $key) !== 1) {
                continue;
            }

            if (! $mapProbed) {
                $probes[] = '/_/x/'.$key.'/_xref.json';
                $mapProbed = true;
            }

            if (! $inventoryProbed && $entry['objects_inv']) {
                $probes[] = '/_/x/'.$key.'/objects.inv';
                $inventoryProbed = true;
            }
        }

        foreach ($this->manifests->mounts($manifestId) as $mount) {
            $build = $mount['build_id'];

            if ($mount['is_primary'] && is_string($build) && preg_match(self::BUILD_ID, strtolower($build)) === 1) {
                $probes[] = '/_/provenance/'.strtolower($build);

                break;
            }
        }

        return $probes;
    }

    /**
     * Store what the probe saw.
     *
     * @param  int  $status  the status the edge answered with no credentials
     * @param  string  $summary  fixed vocabulary; reaches an operator, never a
     *                           reader
     */
    public function record(bool $passed, int $status, string $summary, ?string $host = null): void
    {
        $payload = (string) json_encode([
            'passed' => $passed,
            'status' => $status,
            'summary' => $summary,
            'host' => $host,
            'at' => now()->toIso8601String(),
        ]);

        try {
            Storage::disk('local')->put(self::VERDICT_PATH, $payload);
        } catch (\Throwable $failure) {
            /*
             * 🛑 Not raised, like §20.3's decision log. A containment probe that
             * could not write its verdict must not take the application down —
             * the health endpoint reports `never_run`, which is the honest
             * answer and is already treated as a failure. Reported, like the
             * decision log, so the cause is on record (Q-18).
             */
            SwallowedErrors::report(SwallowSite::ContainmentVerdict, $failure);
        }
    }

    /**
     * The stored verdict, or null when none has been written.
     *
     * @return array{passed: bool, status: int, summary: string, host: string|null, at: string}|null
     */
    public function verdict(): ?array
    {
        try {
            if (! Storage::disk('local')->exists(self::VERDICT_PATH)) {
                return null;
            }

            $raw = (string) Storage::disk('local')->get(self::VERDICT_PATH);
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable $unreadable) {
            // Safe as it stands (health reports `never_run`), but the cause
            // would otherwise be lost (RM-238).
            SwallowedErrors::report(SwallowSite::ContainmentVerdictRead, $unreadable);

            return null;
        }

        if (! is_array($decoded) || ! array_key_exists('passed', $decoded)) {
            return null;
        }

        return [
            'passed' => (bool) $decoded['passed'],
            // 🛑 `is_numeric` then cast, never `is_int`: anything that round-tripped
            // through JSON can arrive as a float or a numeric string.
            'status' => is_numeric($decoded['status'] ?? null) ? (int) $decoded['status'] : 0,
            'summary' => is_string($decoded['summary'] ?? null) ? $decoded['summary'] : '',
            'host' => is_string($decoded['host'] ?? null) ? $decoded['host'] : null,
            'at' => is_string($decoded['at'] ?? null) ? $decoded['at'] : '',
        ];
    }

    /**
     * 🛑 The three states the health endpoint reports, as one function.
     *
     * `not_applicable` only when there is genuinely nothing private to probe —
     * which this class decides from the database, not from a flag an operator
     * could set.
     */
    public function state(): string
    {
        $verdict = $this->verdict();

        if ($verdict !== null) {
            return $verdict['passed'] ? 'passed' : 'failed';
        }

        [$row, $anyPrivate] = $this->candidate();

        /*
         * RM-492: private documentation exists, and none of it is served
         * anywhere the probe could reach: every host is unproven, or every
         * version inactive or out of scope. Nothing leaks, and nothing can be
         * proved either, which doctor says rather than calling it "nothing
         * private".
         */
        if ($row === null) {
            return $anyPrivate ? 'unprobeable' : 'not_applicable';
        }

        return 'never_run';
    }
}
