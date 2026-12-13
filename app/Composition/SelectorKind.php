<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition;

/**
 * §8.7.5's per-mount version selectors.
 *
 * > "Per-mount version selectors MUST include `pinned_build`, `pinned_ref`,
 * > `track_branch`, `track_tag_pattern`, `track_semver_range`,
 * > `latest_release` and `mirror_label`."
 *
 * Nine cases for seven selectors. {@see self::LatestSuccess} is the
 * default and means "whatever built last": §8.7.5 lists what a project
 * composing several repositories needs, it does not require the trivial
 * single-repository case to choose one of them, and making it choose would
 * mean every new project picked a tracking strategy before it had anything
 * to track.
 *
 * {@see self::PinnedCommit} serves §8.20.1's previews, and §8.7.5 is amended in place
 * to record why: **a ref name is namespaced to a repository and a commit id
 * is not.** §8.20.1's preview re-pins the affected mount at the pull
 * request's head, and a head named by ref is resolved inside the *base*
 * repository's builds — so a fork pull request from a branch called
 * `develop` would resolve the base repository's own `develop`, and a
 * reviewer would approve a preview of content the contributor never wrote.
 * None of §8.7.5's seven can express "this commit".
 *
 * 🛑 **The division that matters is {@see self::pins()}.** A pinned selector
 * cannot move on its own: it names a build or a commit, and the same mount
 * resolves to the same bytes forever. Everything else is a *tracking*
 * selector, whose answer changes when the repository changes — which is
 * exactly what §8.8.7 forbids a shipped release from doing, and why
 * promotion rewrites every mount to `pinned_build`.
 */
enum SelectorKind: string
{
    /** Whatever built last and succeeded. The degenerate default. */
    case LatestSuccess = 'latest_success';

    /** A specific build, by id. Immovable. */
    case PinnedBuild = 'pinned_build';

    /** A specific ref, by exact name. The newest successful build of it. */
    case PinnedRef = 'pinned_ref';

    /**
     * A specific commit, by object id. The newest successful build of it.
     *
     * 🛑 The one selector whose value cannot mean something different in
     * another repository. Accepts an abbreviation of seven characters or
     * more, because Bitbucket Cloud's pull-request payloads carry a
     * 12-character head SHA where its push payloads carry 40.
     */
    case PinnedCommit = 'pinned_commit';

    /** A branch, followed. */
    case TrackBranch = 'track_branch';

    /** Tags matching a glob, highest version label wins. */
    case TrackTagPattern = 'track_tag_pattern';

    /** Version labels inside a semantic-version range. */
    case TrackSemverRange = 'track_semver_range';

    /** The highest stable version label, prereleases excluded. */
    case LatestRelease = 'latest_release';

    /**
     * 🛑 The one §8.7.5 argues for at length: the component's build whose
     * version label mirrors the *project version's* own slug, with a
     * fallback when the contributing repository releases on a different
     * cadence.
     */
    case MirrorLabel = 'mirror_label';

    /**
     * Whether this selector names an immovable target (§8.8.7).
     *
     * `pinned_ref` is **not** pinned by this definition, and the distinction
     * is the point: a tag can be force-pushed and a ref therefore names a
     * commit only until someone moves it. §8.8.7's "a shipped release can
     * never drift" is satisfied only by `pinned_build`, which names bytes
     * that already exist.
     *
     * 🛑 Nor is `pinned_commit`, which surprises people, so the reason is
     * here rather than in a review comment: a commit id cannot move, but
     * "the newest successful build **of** that commit" can — rebuild it
     * with a newer toolchain and the selector answers with different bytes
     * from the same commit. Immovable *input* is not immovable *output*,
     * and §8.8.7 is a promise about what is served.
     */
    public function pins(): bool
    {
        return $this === self::PinnedBuild;
    }

    /** Whether {@see MirrorFallback} applies, i.e. this is `mirror_label`. */
    public function usesFallback(): bool
    {
        return $this === self::MirrorLabel;
    }

    /**
     * Whether `selector_value` must be present.
     *
     * The three that need nothing are the ones whose question is complete
     * without an argument: "the last success", "the highest release", and
     * "the label this project version already has".
     */
    public function needsValue(): bool
    {
        return match ($this) {
            self::LatestSuccess, self::LatestRelease, self::MirrorLabel => false,
            default => true,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $kind): string => $kind->value, self::cases());
    }
}
