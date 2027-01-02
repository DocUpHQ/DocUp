<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Artifacts\ArtifactReaper;
use App\Builds\Toolchain\ToolchainPreset;
use App\Composition\SinglePass\ComposedContentKey;
use App\Models\Build;
use App\Models\BuildRequest;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\ProjectVersion;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Which builds are the build one request would make (§8.7.9).
 *
 * The questions {@see BuildPipeline} asks before it starts anything, and the
 * key it gives a build it does start, answered from one place: a build that is
 * looked up under one key and stored under another is either never reused, or
 * reused by somebody it was not made for.
 */
final readonly class BuildIdentity
{
    /**
     * @param  ComponentMount|null  $mount  null before the version is composed, and once a
     *                                      mount is detached (§8.7.20)
     * @param  bool  $composed  whether this is §8.7.12's one build of several components
     */
    private function __construct(
        private BuildRequest $request,
        private ProjectVersion $version,
        private Component $component,
        private BuildPlan $plan,
        private ?ComponentMount $mount,
        private bool $composed,
        private ArtifactReaper $artifacts,
    ) {}

    /**
     * The identity of the build a request would make.
     *
     * 🛑 The MOUNT's path and `base_url_mode` go into both §8.7.9's key and
     * §8.7.11's `$DOCUP_BASE_PATH`, so both read it from here. §8.7.11
     * lets a mount override the component's default, and a key computed
     * from the component's default while the container saw the mount's
     * would be two answers to one question.
     */
    public static function of(
        BuildRequest $request,
        ProjectVersion $version,
        Component $component,
        BuildPlan $plan,
        bool $composed,
    ): self {
        $mount = ComponentMount::query()
            ->where('project_version_id', $version->id)
            ->where('component_id', $component->id)
            ->first();

        return new self($request, $version, $component, $plan, $mount, $composed, app(ArtifactReaper::class));
    }

    /**
     * The address this build is made for, or null when it works at any (§8.7.11).
     *
     * A composed build has several components and one configuration of DocUp's
     * own, whose links are relative. Its key holds no address, so it is never
     * told one.
     */
    public function servedPath(bool $writesItsAddress): ?string
    {
        return $this->composed
            ? null
            : ContentKey::servedPathFor($this->version, $this->mount, $this->component, $writesItsAddress);
    }

    /**
     * §8.7.9's "existing successful build with the same key", or null.
     *
     * 🛑 `published` **or** `success_unpublished`. A build that succeeded and
     * lost the §8.8.4 compare-and-swap is still a complete, validated
     * artifact; refusing to reuse it would mean a second project rebuilding
     * a component because a race it had nothing to do with went the other
     * way. `failed` and `cancelled` are excluded for the obvious reason, and
     * `running` because its bytes do not exist yet.
     *
     * Scoped to the organisation by the content key itself, not by a `where`
     * — see {@see ContentKey} for why the organisation is inside the hash.
     * The `where` is here as well, because a key collision across tenants
     * would be a cross-tenant artifact disclosure and "the hash makes that
     * impossible" is a claim this query should not have to rely on.
     *
     * 🛑 Scoped to the TRUST LEVEL by the key too, for the same reason and
     * by the same mechanism — {@see ContentKey} states it. An untrusted
     * build has no component variables, so its bytes are not
     * interchangeable with a trusted build's of the same commit, and this
     * method's whole job is to decide that two sets of bytes are
     * interchangeable.
     *
     * 🛑 And only one whose files are still there. A wiped version's are not
     * (§8.6.7), nor are those the collector has taken (§8.8.9), and the row of
     * each still says it succeeded. Publishing one serves a site with no pages.
     */
    public function reusable(): ?Build
    {
        return Build::query()
            ->where('organisation_id', $this->version->organisation_id)
            ->whereIn('content_key', $this->keys())
            ->whereIn('state', ['published', 'success_unpublished'])
            // A build the collector has begun to take may still hold some of
            // its files, and published would serve the rest missing (RM-790, B10-13).
            ->whereNull('artifacts_removed_at')
            ->orderBy('finished_at')
            ->get()
            ->first(fn (Build $build): bool => $this->artifacts->holdsAnything($build));
    }

    /**
     * Take this build's key back from every build that can no longer satisfy it.
     *
     * 🛑 `content_key` is UNIQUE for ever, and a build that failed keeps its
     * row. Without this, one failure at a commit refused every later build of
     * it as `superseded`, and the only way to try again was to push another
     * commit. One that succeeded and has lost its files is the same.
     *
     * A build still queued or running keeps its key, which is how a duplicate
     * of it is refused.
     */
    public function release(): void
    {
        $finished = Build::query()
            ->where('organisation_id', $this->version->organisation_id)
            ->whereIn('content_key', $this->keys())
            ->whereNotIn('state', ['queued', 'running'])
            ->get();

        foreach ($finished as $build) {
            if (in_array($build->state, ['failed', 'cancelled'], true) || ! $this->artifacts->holdsAnything($build)) {
                $build->forceFill(['content_key' => self::unshared($build->id)])->save();
            }
        }
    }

    /** Whether the same build is queued or running for somebody else. */
    public function isInFlight(): bool
    {
        return Build::query()
            ->where('organisation_id', $this->version->organisation_id)
            ->whereIn('content_key', $this->keys())
            ->whereIn('state', ['queued', 'running'])
            ->exists();
    }

    /**
     * The key and the address to open a build under, before its repository has
     * been read.
     *
     * Whether the address belongs in it is a guess: what this component's last
     * successful build turned out to need. Guessing wrong costs nothing but a
     * correction in {@see self::settle()}. Not guessing would open every
     * version of such a component under one key, and a push that builds two of
     * them at once would have the second refused as a duplicate of the first.
     *
     * 🛑 The key falls back to one derived from the build id when the plan
     * pinned no commit, and that is not a shortcut: `content_key` is `UNIQUE`
     * and `NOT NULL`, and a build that cannot be identified by its inputs must
     * still have a key that collides with nothing. No other build can ever
     * match it, so an unidentifiable build is never reused rather than being
     * reused by accident.
     *
     * @param  string  $buildId  raw 16 bytes
     * @return array{content_key: string, base_path: string|null}
     */
    public function opening(string $buildId): array
    {
        $writes = ServedAddress::wasWrittenInto($this->component);

        return [
            'content_key' => $this->key($writes) ?? self::unshared($buildId),
            'base_path' => $this->servedPath($writes),
        ];
    }

    /**
     * 🛑 §8.7.11: give a build the address it will be served from, once its
     * generator is known to need that, and identify it by it (RM-388).
     *
     * At the first moment anything knows the generator, and before anything has
     * run. Both halves happen together, because a build that was told an
     * address and did not carry it in its key would be reused at addresses
     * where it has no styles.
     *
     * Another build may already hold the corrected key: the same component at
     * the same path on another project's host, started at the same moment. This
     * one is then given a key of its own and built, and is not shared.
     */
    public function settle(Build $build, ToolchainPreset $preset): void
    {
        $path = $this->servedPath($preset->writesItsAddress);

        if ($path === $build->base_path) {
            return;
        }

        $unshared = self::unshared($build->id);

        try {
            $build->forceFill([
                'base_path' => $path,
                'content_key' => $this->key($preset->writesItsAddress) ?? $unshared,
            ])->save();
        } catch (UniqueConstraintViolationException) {
            $build->forceFill(['base_path' => $path, 'content_key' => $unshared])->save();
        }
    }

    /**
     * Every key an existing build could satisfy this request under.
     *
     * 🛑 Two, because the generator is not known until the repository has been
     * read, and it decides whether the address is part of the build (§8.7.11,
     * RM-388). One commit has one generator, so at most one of the two keys
     * can name a build: {@see self::settle()} gives every build the key its
     * generator calls for.
     *
     * @return list<string>
     */
    private function keys(): array
    {
        return array_values(array_unique(array_filter(
            [$this->key(false), $this->key(true)],
            static fn (?string $key): bool => $key !== null,
        )));
    }

    /**
     * §8.7.9's key, or null when this plan cannot be identified.
     *
     * 🛑 Null rather than a guess for a plan that pinned no commit. The planner
     * always pins one, so this is a state the pipeline does not produce —
     * narrowed rather than asserted, because the consequence of a wrong key is
     * two projects sharing bytes and the consequence of a null is one extra
     * build.
     */
    private function key(bool $writesItsAddress): ?string
    {
        /*
         * 🛑 Derived here, once, from the same predicate the other two
         * control points use. {@see BuildRequest::untrustedSource()} exists
         * so "the three control points cannot drift apart" — the credential
         * withholding, the variable withholding, and now the key. A fourth
         * answer to "is this build trusted?" computed locally is exactly
         * the drift that predicate was written to prevent.
         */
        $untrusted = $this->request->untrustedSource();

        if ($this->composed) {
            // §8.7.12's build has several components, so §8.7.9's key is
            // over the ordered set of them. See ComposedContentKey.
            return ComposedContentKey::compute($this->version->organisation_id, $this->plan, $untrusted, $this->publicVariables($untrusted));
        }

        /*
         * 🛑 `orderedSources()` is a list of `sourceId:sha` STRINGS for the
         * plan digest, not the rows — so the commit is read from `sources`
         * directly. A `mount` build has exactly one source. The commit comes
         * from the plan because the plan is what pinned it.
         */
        $commit = $this->plan->sources[0]['commit_sha'] ?? null;

        if (! is_string($commit) || $commit === '') {
            return null;
        }

        return ContentKey::compute(
            organisationId: $this->version->organisation_id,
            componentId: $this->component->id,
            commitSha: $commit,
            ref: $this->plan->sources[0]['ref'],
            configDigest: $this->plan->configDigest,
            envDigest: $this->plan->envDigest,
            pipelineVersion: $this->plan->pipelineVersion,
            untrustedSource: $untrusted,
            servedPath: $this->servedPath($writesItsAddress),
            publicVariables: $this->publicVariables($untrusted),
        );
    }

    /**
     * The digest of the variables this build's environment gets (RM-825):
     * public values, and secret ones by their ciphertext's digest; none for
     * an untrusted source, which gets no variables at all (§8.5.10).
     */
    private function publicVariables(bool $untrusted): ?string
    {
        return $untrusted ? null : ContentKey::publicVariablesDigest(ComponentEnvironment::keyMaterialOf($this->component));
    }

    /** A key no other build can have, for one that must not be shared. */
    private static function unshared(string $buildId): string
    {
        return hash('sha256', 'docup.build:'.bin2hex($buildId));
    }
}
