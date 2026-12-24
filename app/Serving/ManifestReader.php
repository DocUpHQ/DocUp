<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

use App\Access\ComponentCeiling;
use App\Access\EffectiveAccess;
use App\Artifacts\ArtifactIngestor;
use App\Artifacts\ArtifactStore;
use App\Artifacts\ChromeInjector;
use App\Artifacts\FileManifest;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Operations\Exceptions\UnreadableStoredFormat;
use App\Operations\StoredFormats;
use App\Support\Uuid;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reads the two manifests the serving path needs (§8.8.3, §8.7.18).
 *
 * There are two, and they are easy to confuse:
 *
 * - The **version manifest** (§8.8.3) is a database row naming the component
 *   mounts a version serves and the build behind each. It is what
 *   `project_versions.published_manifest_id` points at.
 * - The **file manifest** (§8.7.18) is `manifest.json` in the artifact store,
 *   mapping each path to its sha256, size and content type. There is one per
 *   build.
 *
 * 🛑 Both are **immutable**, which is what makes caching them safe rather than
 * merely fast. §10.4 forbids updating a manifest row — a change is a new
 * revision — and §8.8.1 makes artifacts write-once. So a cache entry keyed on a
 * manifest id or a build id can never be stale, and needs no epoch and no
 * invalidation. §10.8's `serving_epoch` has maximum staleness 0 for exactly this
 * reason: the pointer moves, the thing pointed at never does.
 *
 * 🛑 This class reads the file manifest through {@see ArtifactStore}, never with
 * a file function, and an architecture test forbids a file function anywhere in
 * `App\Serving`. The manifest is metadata DocUp wrote, not documentation — but
 * the boundary is kept absolute, because "it is only metadata" is how the first
 * documentation byte ends up in PHP.
 */
final class ManifestReader
{
    /**
     * 🛑 The **shape** of the cached composition entry, carried in its key.
     *
     * {@see self::composition()} caches `mounts_json` with `rememberForever`
     * against an immutable manifest id, so an entry written by an older DocUp
     * is read by a newer one for ever — there is no TTL and nothing invalidates
     * it, by design. So a change to the cached shape lands by bumping this:
     * the old keys are simply never addressed again. A reader that once
     * dropped §8.7.7's `min_access` (until 2026-12-06) left installations
     * holding entries with three keys per mount where the gate needs four,
     * and because an absent ceiling fails **closed**, restoring the field
     * without a bump would have 404'd every composed document on upgrade
     * rather than serving it unprotected.
     *
     * 🛑 Not an epoch, and §10.8 is the reason it must not be one. An epoch
     * tracks a change in the **data** and lives on the row the data came from;
     * this tracks a change in the shape **this class** writes into the cache,
     * which no row knows about and no domain event bumps. Putting it in §10.8's
     * registry would make the registry claim a protection the database cannot
     * provide. {@see ChromeInjector::VERSION} is the same device
     * for the same reason — and like that constant, this one is bumped by the
     * change that alters the shape, in the same commit.
     */
    private const string COMPOSITION_SHAPE = '2';

    /** The stored format each manifest column holds, by {@see StoredFormats}' names. */
    private const array COLUMN_FORMATS = [
        'mounts_json' => 'version-manifest',
        'nav_json' => 'version-nav',
        'xref_json' => 'xref-map',
    ];

    /**
     * {@see self::currentCeilings()}' answers, by the request that asked.
     *
     * Static because one request holds several of these readers: the search, its
     * result links and the gate each have one. Keyed weakly, so an entry goes
     * with its request and the next one starts with nothing.
     *
     * @var \WeakMap<Request, array<string, array<string, AccessLevel>>>|null
     */
    private static ?\WeakMap $ceilings = null;

    /**
     * The last build's file manifest decoded for this request (RM-535).
     *
     * A document request asked for it to resolve, to deliver and for the 404
     * page, and each time fetched and unserialised the whole map from Valkey:
     * megabytes and milliseconds per ask on a large site. Kept per request,
     * as the ceilings are, so it goes with the request.
     *
     * 🛑 One build, not every build read. A console command or a queue worker
     * keeps one request for its whole life, and a map of every manifest it
     * ever read would be held in memory until it exits.
     *
     * @var \WeakMap<Request, array<string, array<string, array{sha256: string, bytes: int, content_type: string}>>>|null
     */
    private static ?\WeakMap $decodedFiles = null;

    /** Whether {@see self::forgetDecoded()} is already registered to run when the request ends. */
    private static bool $forgetsAtTermination = false;

    /**
     * 🛑 How long a build's file manifest stays in Valkey after it is read
     * (RM-536): a week, not for ever. Each published build left megabytes
     * there for good, saved and reloaded at every restart, until the host ran
     * out of memory. A build read after a week is read from the store again.
     */
    private const int FILES_TTL_SECONDS = 604_800;

    /**
     * 🛑 How long a build with no readable file manifest is remembered: half
     * a minute. Remembered with the rest, an artifact volume not yet mounted
     * at start-up, or a build half-way back from quarantine, made every page
     * of that build a 404 for the whole week, with nothing logged (RM-797,
     * B09-9).
     */
    private const int MISSING_TTL_SECONDS = 30;

    /**
     * @param  ArtifactStore  $store  where manifests are kept
     * @param  OrganisationContext  $context  a manifest is read across organisations
     * @param  Resolver  $resolver  the one mount matcher (§4.3/7)
     */
    public function __construct(
        private readonly ArtifactStore $store,
        private readonly OrganisationContext $context,
        /*
         * 🛑 The one mount matcher, not a second one. {@see self::ceilingForPath()}
         * has to know which component answers a path, and §4.3/7 gives mount
         * resolution exactly one call site — so it asks the Resolver rather
         * than reaching for `SegmentPrefix` itself. A longest-segment-prefix
         * match written twice is two answers to "which component owns this
         * URL", and this is the surface where those two answers decide who may
         * read it.
         */
        private readonly Resolver $resolver,
    ) {}

    /**
     * The component mounts a version manifest names.
     *
     * 🛑 `is_primary` is carried because §8.7.19 needs it: "only the
     * **primary** component mount MAY emit `pdf`, `epub` and `htmlzip`."
     * `Publisher` writes the flag into `mounts_json`, and without it the
     * downloads endpoint would have to guess — and the only guess available,
     * "the mount at the version root", is right only while there is exactly
     * one mount.
     *
     * 🛑 `min_access` is carried because §8.7.7 needs it: the ceiling is
     * "denormalised into the published manifest, and **re-evaluated on every
     * request after mount matching**". It is read through
     * {@see self::ceilingFor()} rather than by indexing this array, so the
     * fail-closed default has one home.
     *
     * @param  string  $manifestId  raw 16 bytes
     * @return list<array{mount_path: string, build_id: string|null, is_primary: bool, min_access: string, notfound_root_absolute?: bool|null}>
     */
    public function mounts(string $manifestId): array
    {
        $ceilings = $this->currentCeilings($manifestId);

        return array_map(static function (array $mount) use ($ceilings): array {
            $published = AccessLevel::tryFrom($mount['min_access']) ?? AccessLevel::Restricted;
            $current = $mount['build_id'] === null ? null : ($ceilings[$mount['build_id']] ?? null);

            $mount['min_access'] = ($current !== null && $current->stricter($published) ? $current : $published)->value;

            return $mount;
        }, $this->composition($manifestId)['mounts']);
    }

    /**
     * Read several manifests' current ceilings in one query, for a caller about
     * to ask about each of them: a version list, or a search across projects.
     *
     * Without it each manifest costs a query of its own, and the cost of a
     * listing would grow with what it lists.
     *
     * @param  list<string|null>  $manifestIds  raw 16 bytes; null is a version with nothing published
     */
    public function prepare(array $manifestIds): void
    {
        $request = request();

        if ($request->route() !== null) {
            $held = self::ceilings()[$request] ?? [];
            $missing = array_values(array_diff(array_unique(array_filter($manifestIds, is_string(...))), array_map(strval(...), array_keys($held))));

            self::ceilings()[$request] = $held + $this->readCeilings($missing);
        }
    }

    /**
     * 🛑 What each published build's component demands **now** (§8.7.7, RM-447).
     *
     * A manifest is immutable, so the ceiling in it is the one of the day it was
     * published. A component tightened since then was still served at the old
     * level: harmless while the version was at least as private, and a
     * disclosure the day somebody opened the project, or rolled back. The
     * stricter of the two applies. A loosened component does not open anything
     * here, because the published value still stands until a new publish.
     *
     * 🛑 Read from the database and never from the cache: this value changes,
     * and a stale one is the fault being fixed. It is one indexed read, kept for
     * the request it was made in, because a listing asks once per link. Outside
     * a routed request there is no such moment to keep it for, so a queue worker
     * reads it each time.
     *
     * @param  string  $manifestId  raw 16 bytes
     * @return array<string, AccessLevel> by build id, as UUID text
     */
    private function currentCeilings(string $manifestId): array
    {
        $this->prepare([$manifestId]);

        return self::ceilings()[request()][$manifestId] ?? $this->readCeilings([$manifestId])[$manifestId];
    }

    /** @return \WeakMap<Request, array<string, array<string, AccessLevel>>> */
    private static function ceilings(): \WeakMap
    {
        return self::$ceilings ??= new \WeakMap;
    }

    /**
     * @param  list<string>  $manifestIds
     * @return array<string, array<string, AccessLevel>> one entry for every manifest asked about
     */
    private function readCeilings(array $manifestIds): array
    {
        $ceilings = array_fill_keys($manifestIds, []);

        foreach ($manifestIds === [] ? [] : $this->context->acrossAllOrganisations(
            static fn (): array => DB::table('manifest_builds')
                ->join('components', 'components.id', '=', 'manifest_builds.component_id')
                ->whereIn('manifest_builds.manifest_id', $manifestIds)
                ->get(['manifest_builds.manifest_id', 'manifest_builds.build_id', 'components.min_access'])
                ->all(),
        ) as $row) {
            if (is_string($row->manifest_id) && is_string($row->build_id)) {
                $ceilings[$row->manifest_id][Uuid::toText($row->build_id)]
                    = AccessLevel::tryFrom(is_string($row->min_access) ? $row->min_access : '') ?? AccessLevel::Restricted;
            }
        }

        return $ceilings;
    }

    /**
     * Which mount answers a path, or null when none does.
     *
     * @param  string  $manifestId  raw 16 bytes
     * @param  string  $path  relative to the version root
     */
    public function mountPathFor(string $manifestId, string $path): ?string
    {
        return $this->resolver->resolveMount($this->mounts($manifestId), $path)?->mountPath;
    }

    /**
     * 🛑 §8.7.7's ceiling for whichever component answers `$path`, or
     * {@see ComponentCeiling::none()} when none does.
     *
     * For every caller that holds a version and a path but has not matched a
     * mount of its own: the document proxy, the addons payload and the
     * analytics beacon. The last two are each specified as "authorised
     * identically to the HTML" (§8.15.2) and each was passing four of §12.3's five inputs. The match happens here,
     * once, through the same {@see Resolver} the document path uses — which is
     * what lets the proxy supply the ceiling to its **existing** gate call
     * instead of making a second one, and §20.3 is why that matters: two
     * authorisations for one reader request are two rows for one page view.
     *
     * 🛑 **`none()` is "§8.7.7 does not apply", not "no ceiling needed".** The
     * requirement is explicit that the ceiling is re-evaluated *after mount
     * matching*; where nothing is published there is no manifest and where no
     * mount matches there is no component, so there is no snapshot to consult
     * and the other four conjuncts decide alone — as they did before this
     * method existed. That is why this one may answer `none()` while
     * {@see self::ceilingFor()} may not: here it means no component was
     * identified, and there it would mean one was identified and then ignored.
     * It says so with `none()` rather than null, which the kernel could not tell from
     * a caller that never asked (B-02).
     *
     * @param  string|null  $manifestId  raw 16 bytes, or null when the version
     *                                   has nothing published
     * @param  string  $path  relative to the version root, as
     *                        {@see Route::$remainder} spells it
     */
    public function ceilingForPath(?string $manifestId, string $path): ComponentCeiling
    {
        if ($manifestId === null) {
            return ComponentCeiling::none();
        }

        $match = $this->resolver->resolveMount($this->mounts($manifestId), $path);

        if ($match === null) {
            return ComponentCeiling::none();
        }

        return ComponentCeiling::of($this->ceilingFor($manifestId, $match->mountPath));
    }

    /**
     * 🛑 §8.7.7's ceiling for one **matched** mount — the single place it is
     * read, and it never answers "no ceiling".
     *
     * > "`components.min_access` MUST be a confidentiality **ceiling owned by
     * > the source**: validated when a mount is created, denormalised into the
     * > published manifest, and **re-evaluated on every request after mount
     * > matching**."
     *
     * Three things live here rather than at each caller:
     *
     * 🛑 **It returns a level, never null.** The first implementation lived in
     * `DocumentController` as `AccessLevel::tryFrom($row['min_access'] ?? '')`
     * behind an `if ($ceiling !== null)`, and that nullability is what let the
     * whole requirement die quietly when this reader stopped carrying the
     * field: the guard simply stopped entering and nothing failed. A
     * non-nullable answer means a caller cannot skip the conjunct by accident
     * — it has to pass *something* to {@see EffectiveAccess}, and
     * the only value available is the right one.
     *
     * 🛑 **A mount path this manifest does not name is `restricted`.** Callers
     * reach here with a path {@see Resolver::resolveMount()} already matched
     * against this same array, so it is unreachable in practice — and it is the
     * strictest level anyway, because the one way to arrive here with an
     * unknown path is for the two reads to have disagreed, and a disagreement
     * about which component answers a URL is not a thing to resolve in favour
     * of the reader.
     *
     * 🛑 **The lattice is re-checked even though {@see self::loadMounts()}
     * already did.** It costs one `tryFrom` and it puts the fail-closed rule
     * where somebody reading the gate will see it, rather than only in the
     * loader forty lines away. The `@return` shape above is what keeps the
     * **key** honest — Larastan rejects a loader that stops emitting it, which
     * is the static half of the regression this method exists to stop.
     *
     * @param  string  $manifestId  raw 16 bytes
     * @param  string  $mountPath  as {@see MountMatch::$mountPath} spells it —
     *                             relative to the version root, `''` for the
     *                             primary mount
     */
    public function ceilingFor(string $manifestId, string $mountPath): AccessLevel
    {
        foreach ($this->mounts($manifestId) as $mount) {
            if ($mount['mount_path'] === $mountPath) {
                return AccessLevel::tryFrom($mount['min_access']) ?? AccessLevel::Restricted;
            }
        }

        return AccessLevel::Restricted;
    }

    /**
     * One build's file manifest, as a path => entry map.
     *
     * @param  string  $buildIdText  canonical UUID text, as the manifest stores it
     * @return array<string, array{sha256: string, bytes: int, content_type: string}>
     */
    public function files(string $buildIdText): array
    {
        $request = request();
        $held = self::decodedFiles()[$request] ?? [];

        if (isset($held[$buildIdText])) {
            return $held[$buildIdText];
        }

        $key = 'manifest:files:'.$buildIdText;
        /** @var array<string, array{sha256: string, bytes: int, content_type: string}>|null $files */
        $files = Cache::get($key);

        if (! is_array($files)) {
            $files = $this->loadFiles($buildIdText);
            Cache::put($key, $files, $files === [] ? self::MISSING_TTL_SECONDS : self::FILES_TTL_SECONDS);
        }

        self::decodedFiles()[$request] = [$buildIdText => $files];

        if (! self::$forgetsAtTermination) {
            self::$forgetsAtTermination = true;
            app()->terminating(static fn () => self::forgetDecoded());
        }

        return $files;
    }

    /**
     * Forget a build's cached manifests, when its files are gone (RM-536).
     *
     * @param  string  $buildIdText  canonical UUID text
     */
    public static function forgetBuild(string $buildIdText): void
    {
        Cache::forget('manifest:files:'.$buildIdText);
        Cache::forget('manifest:nav:'.$buildIdText);
    }

    /**
     * Drop every manifest decoded in memory (RM-535). Run when the request
     * ends, so nothing decoded for one request is read by the next one a
     * long-lived process handles.
     */
    public static function forgetDecoded(): void
    {
        self::$decodedFiles = null;
        self::$forgetsAtTermination = false;
    }

    /** @return \WeakMap<Request, array<string, array<string, array{sha256: string, bytes: int, content_type: string}>>> */
    private static function decodedFiles(): \WeakMap
    {
        return self::$decodedFiles ??= new \WeakMap;
    }

    /**
     * 🛑 §8.7.16's per-version cross-reference map, by component key.
     *
     * One cached read of an immutable row, like {@see self::mounts()}. The
     * map is what `/_/x/{component_key}/{path}` resolves against and what
     * §8.7.17 hands to the addons payload, and both of those are on the
     * reader's path — so it must be answerable without touching a build.
     *
     * @param  string  $manifestId  raw 16 bytes
     * @return array<string, array{mount_path: string, build_id: string|null, objects_inv: bool}>
     */
    public function crossReferences(string $manifestId): array
    {
        /** @var array<string, array{mount_path: string, build_id: string|null, objects_inv: bool}> */
        return Cache::rememberForever(
            'manifest:xref:'.bin2hex($manifestId),
            fn (): array => $this->loadCrossReferences($manifestId),
        );
    }

    /**
     * 🛑 §8.7.15's generated redirects for shadowed paths.
     *
     * Keyed by the path relative to the version root, exactly as the
     * resolver's remainder spells it, so the lookup on the serving path is
     * an array read rather than a comparison.
     *
     * @param  string  $manifestId  raw 16 bytes
     * @return array<string, string>
     */
    public function shadowRedirects(string $manifestId): array
    {
        return $this->composition($manifestId)['shadow_redirects'];
    }

    /**
     * 🛑 Both halves of `mounts_json`, cached together.
     *
     * One cache read, not two. Every document request asks for the mounts,
     * and it also asks for the shadow redirects — and the
     * two come out of the same immutable column, so caching them apart
     * would double the round trips on the hottest path in the product to
     * re-read one document. §9.2's budgets are per request, and "one more
     * small read" is how they go.
     *
     * @param  string  $manifestId  raw 16 bytes
     * @return array{mounts: list<array{mount_path: string, build_id: string|null, is_primary: bool, min_access: string, notfound_root_absolute?: bool|null}>, shadow_redirects: array<string, string>}
     */
    private function composition(string $manifestId): array
    {
        /** @var array{mounts: list<array{mount_path: string, build_id: string|null, is_primary: bool, min_access: string, notfound_root_absolute?: bool|null}>, shadow_redirects: array<string, string>} */
        return Cache::rememberForever(
            // 🛑 The shape version first, so an entry written before
            // `min_access` was restored is unaddressable. See
            // {@see self::COMPOSITION_SHAPE}.
            'manifest:composition:'.self::COMPOSITION_SHAPE.':'.bin2hex($manifestId),
            fn (): array => [
                'mounts' => $this->loadMounts($manifestId),
                'shadow_redirects' => $this->loadShadowRedirects($manifestId),
            ],
        );
    }

    /**
     * §8.7.6's spliced navigation for one version, as stored.
     *
     * @param  string  $manifestId  raw 16 bytes
     * @return array<array-key, mixed>
     */
    public function navigation(string $manifestId): array
    {
        /** @var array<array-key, mixed> */
        return Cache::rememberForever(
            'manifest:navigation:'.bin2hex($manifestId),
            function () use ($manifestId): array {
                $nodes = $this->decodeColumn($manifestId, 'nav_json')['nodes'] ?? null;

                return is_array($nodes) ? $nodes : [];
            },
        );
    }

    /**
     * §8.7.6's stored nav fragment for one build, or null.
     *
     * 🛑 Read through {@see ArtifactStore}, never with a file function, for
     * the reason in the class note: the boundary is kept absolute even for
     * metadata DocUp itself wrote, because "it is only metadata" is how the
     * first documentation byte ends up in PHP.
     *
     * Cached forever like everything else here, and for the same reason: a
     * build's artifact is write-once (§8.8.1), so the bytes behind this key
     * can never change. Nothing on the serving path calls it — the fragment
     * is read at **publish**, to be spliced into a manifest — but it lives
     * here so the one place that knows how to read a build's stored
     * metadata stays one place.
     *
     * @param  string  $buildIdText  canonical UUID text
     */
    public function navFragment(string $buildIdText): ?string
    {
        /** @var string|null */
        return Cache::rememberForever(
            'manifest:nav:'.$buildIdText,
            fn (): ?string => $this->store->get(
                $this->storageKeyFor($buildIdText, ArtifactIngestor::NAV_LEAF),
            ),
        );
    }

    /**
     * The storage key for a manifest path inside one build.
     *
     * 🛑 Here rather than on {@see FileOutcome}, because §8.8.1's prefix has
     * exactly **one** construction site and an architecture test counts them.
     * `FileOutcome` built it until that test caught the second site — which is
     * how a slug reaches a storage key: not by anyone deciding to put one
     * there, but by a second place that assembles the path and later grows a
     * convenience.
     *
     * This class is allowed to ask because it already holds the store. It asks
     * rather than concatenating, so the grammar still lives in one place.
     *
     * @param  string  $buildIdText  canonical UUID text, as the manifest stores it
     * @param  string  $manifestPath  e.g. `html/index.html`
     */
    public function storageKeyFor(string $buildIdText, string $manifestPath): string
    {
        return $this->store->prefixFor(Uuid::toBytes($buildIdText)).'/'.$manifestPath;
    }

    /**
     * @param  string  $manifestId  raw 16 bytes
     * @return list<array{mount_path: string, build_id: string|null, is_primary: bool, min_access: string, notfound_root_absolute?: bool|null}>
     */
    private function loadMounts(string $manifestId): array
    {
        $stored = $this->decodeColumn($manifestId, 'mounts_json')['mounts'] ?? null;

        if (! is_array($stored)) {
            return [];
        }

        $mounts = [];

        foreach ($stored as $mount) {
            if (! is_array($mount)) {
                continue;
            }

            $path = $mount['mount_path'] ?? null;
            $build = $mount['build_id'] ?? null;
            $ceiling = $mount['min_access'] ?? null;

            if (! is_string($path)) {
                continue;
            }

            $mounts[] = [
                'mount_path' => $path,
                'build_id' => is_string($build) ? $build : null,

                /*
                 * 🛑 Absent means NOT primary, never "probably". A manifest
                 * written before the flag existed, or one whose JSON a
                 * restore truncated, must not make an arbitrary mount the one
                 * that emits downloads — §8.7.19's whole purpose is that the
                 * answer be unambiguous. A version with no primary mount has
                 * no downloads, which is a 404 the operator can act on.
                 */
                'is_primary' => ($mount['is_primary'] ?? false) === true,

                /*
                 * 🛑 §8.7.7's ceiling, and absent means the **strictest**
                 * level — the opposite default from `is_primary` directly
                 * above, which is deliberate rather than an oversight.
                 *
                 * The two flags fail in opposite directions because they
                 * decide opposite things. A missing `is_primary` must not
                 * promote an arbitrary mount to the one that emits downloads,
                 * so absent is "not primary". A missing `min_access` decides
                 * who may read the mount **at all**, so absent must be
                 * `restricted`: a truncated restore then stops serving the
                 * component, which is a 404 an operator can act on, rather
                 * than serving it to everybody, which is a disclosure nobody
                 * observes. §8.7.7 calls the alternative "a declassification
                 * primitive".
                 *
                 * 🛑 And the value is checked against the lattice, not merely
                 * for being a string: `AccessLevel::tryFrom()` returning null
                 * is how `'Members'`, `'private'` or a truncated `'restric'`
                 * in a hand-edited manifest becomes the strictest ceiling
                 * instead of none at all.
                 */
                'min_access' => is_string($ceiling) && AccessLevel::tryFrom($ceiling) instanceof AccessLevel
                    ? $ceiling
                    : AccessLevel::Restricted->value,

                /*
                 * §8.11.5. Absent or not a boolean is "unknown", and the
                 * chain reads unknown as root-absolute: every manifest
                 * written before the flag existed lands here, and none of them may
                 * have their 404 pages served at a prefix on a guess.
                 */
                'notfound_root_absolute' => is_bool($mount['notfound_root_absolute'] ?? null)
                    ? $mount['notfound_root_absolute']
                    : null,
            ];
        }

        return $mounts;
    }

    /**
     * One JSON column of one manifest row, decoded.
     *
     * Read across organisations, like the routing snapshot and for the same
     * reason: the reader has supplied a hostname and a path, and the tenant
     * was already decided by the host. Re-deriving it here would be a second
     * answer to a settled question, and two answers is how they disagree.
     *
     * @param  string  $manifestId  raw 16 bytes
     * @param  key-of<self::COLUMN_FORMATS>  $column
     * @return array<array-key, mixed>
     *
     * @throws UnreadableStoredFormat when a newer release wrote the column
     */
    private function decodeColumn(string $manifestId, string $column): array
    {
        $json = $this->context->acrossAllOrganisations(
            fn (): mixed => DB::table('project_version_manifests')
                ->where('id', $manifestId)
                ->value($column),
        );

        if (! is_string($json)) {
            return [];
        }

        $decoded = json_decode($json, true);
        $decoded = is_array($decoded) ? $decoded : [];

        // 🛑 §15.3: before anything reads a field, and before anything is cached
        // for ever.
        StoredFormats::assertReadable(self::COLUMN_FORMATS[$column], $decoded);

        return $decoded;
    }

    /**
     * @param  string  $manifestId  raw 16 bytes
     * @return array<string, array{mount_path: string, build_id: string|null, objects_inv: bool}>
     */
    private function loadCrossReferences(string $manifestId): array
    {
        $components = $this->decodeColumn($manifestId, 'xref_json')['components'] ?? null;

        if (! is_array($components)) {
            return [];
        }

        $map = [];

        foreach ($components as $key => $entry) {
            // A key of digits is an int once decoded; it is still the component's key (RM-797, B09-12).
            $key = (string) $key;

            if (! is_array($entry)) {
                continue;
            }

            $mountPath = $entry['mount_path'] ?? null;
            $buildId = $entry['build_id'] ?? null;

            if (! is_string($mountPath)) {
                continue;
            }

            $map[$key] = [
                'mount_path' => $mountPath,
                'build_id' => is_string($buildId) ? $buildId : null,

                /*
                 * Absent means NO inventory, never "probably". §8.7.16 wants
                 * `objects.inv` served "directly at a stable path with no
                 * redirect"; handing off a key that is not there would make
                 * a MkDocs component answer 500 to an intersphinx probe
                 * instead of 404.
                 */
                'objects_inv' => ($entry['objects_inv'] ?? false) === true,
            ];
        }

        return $map;
    }

    /**
     * @param  string  $manifestId  raw 16 bytes
     * @return array<string, string>
     */
    private function loadShadowRedirects(string $manifestId): array
    {
        $redirects = $this->decodeColumn($manifestId, 'mounts_json')['shadow_redirects'] ?? null;

        if (! is_array($redirects)) {
            return [];
        }

        $map = [];

        foreach ($redirects as $from => $to) {
            if (is_string($from) && is_string($to)) {
                $map[$from] = $to;
            }
        }

        return $map;
    }

    /**
     * @return array<string, array{sha256: string, bytes: int, content_type: string}>
     */
    private function loadFiles(string $buildIdText): array
    {
        $key = $this->store->keyFor(Uuid::toBytes($buildIdText), 'manifest').'/manifest.json';
        $bytes = $this->store->get($key);

        if ($bytes === null) {
            /*
             * A published manifest naming a build whose manifest.json is gone.
             * Returning an empty map makes every path a 404, which is the
             * correct answer — the build's bytes may have been swept (§8.8.9) —
             * and is far better than a 500: a reader gets "not found" rather
             * than an error page, and the operator sees the 404 rate rather
             * than an exception storm. And a warning that names the build,
             * because a 404 rate says nothing about which (RM-797, B09-9).
             */
            Log::warning('a published build has no readable file manifest; its pages answer 404', ['build' => $buildIdText]);

            return [];
        }

        $manifest = FileManifest::decode($bytes);
        $files = [];

        foreach ($manifest->paths() as $path) {
            $entry = $manifest->get($path);

            if ($entry !== null) {
                $files[$path] = $entry;
            }
        }

        return $files;
    }
}
