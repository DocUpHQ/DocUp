<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition\Navigation;

use App\Composition\CompositionRefused;
use App\Composition\CompositionRejection;

/**
 * 🛑 §8.7.6's second layer: the project's own arrangement of contributed
 * navigation.
 *
 * > "Each project version holds a **layout tree** whose nodes are labels,
 * > literal links or `{"include": "<component key>"}` placeholders, spliced
 * > in with that mount's prefix applied to every href. The project
 * > therefore arranges contributing content **by topic** — which is what
 * > 'one coherent navigation tree' means — while repositories keep their
 * > internal ordering."
 *
 * That sentence is the whole feature and it is worth reading twice. Without
 * the layout tree, a project composed of three repositories gets three
 * sections named after three repositories, which is a directory, not a
 * manual. With it, the project says "Getting started", "Reference",
 * "Operations", and each of those pulls whichever component's fragment
 * belongs there — so a reader never learns that the reference section comes
 * from a different repository, which is the point.
 *
 * 🛑 **Two degradation rules, and they are not symmetric** (§8.7.6):
 *
 *  - "A missing fragment degrades to a labelled section." The component is
 *    mounted, its build simply has no nav. The reader sees the heading and
 *    the content is still reachable; nothing fails. 🛑 The heading links to
 *    the component's root (RM-296), and that link is how a reader who may not
 *    open the component is not told its name: §8.12.9's filter judges links.
 *  - "An unresolvable include on a **required** mount fails the publish."
 *    The include names a component this version does not mount at all.
 *    On a required mount that is a composition the operator believes they
 *    have and do not — so it fails closed, which is also what §8.7.20 says
 *    about required mounts that cannot resolve.
 */
final readonly class LayoutTree
{
    /** The operator's tree is bounded too; a different limit from a fragment's. */
    public const MAX_DEPTH = 8;

    public const MAX_NODES = 500;

    /**
     * Splice a layout against the fragments the composition resolved.
     *
     * @param  mixed  $layout  `project_versions.layout_json`, or null for none
     * @param  array<array-key, NavFragment>  $fragments  component key => its fragment,
     *                                                    already prefixed with that mount's path
     * @param  array<array-key, bool>  $required  component key => whether the mount is required
     * @param  array<array-key, string>  $roots  component key => its mount path, '' at the version root
     * @return list<NavNode>
     *
     * @throws CompositionRefused when an include names no mounted component, or the layout leaves a required mount out
     */
    public static function splice(mixed $layout, array $fragments, array $required, array $roots): array
    {
        if (! is_array($layout) || $layout === []) {
            return self::degenerate($fragments, $roots);
        }

        /*
         * 🛑 A required mount the layout leaves out fails the publish
         * (RM-563, §8.7.6 as clarified): its pages would be served with no
         * way to them in the menu, which is the missing section the rule
         * exists to prevent.
         */
        $included = self::includes($layout, 1);

        foreach ($required as $key => $isRequired) {
            if ($isRequired && ! in_array((string) $key, $included, true)) {
                throw CompositionRefused::of(
                    CompositionRejection::NavIncludeUnresolvable,
                    '"'.$key.'" is a required mount and the layout does not include it',
                );
            }
        }

        $budget = self::MAX_NODES;

        return self::spliceList($layout, $fragments, $required, $roots, 1, $budget);
    }

    /**
     * What is wrong with a layout an operator is setting, in words (RM-563).
     *
     * 🛑 Every item the splice would skip is reported here instead, because
     * skipped is silent: a layout in the wrong shape published an empty menu,
     * and an include with a typo published without its section.
     *
     * @param  mixed  $layout  the layout as submitted
     * @param  array<string, bool>  $mounts  component key => whether the mount is required, for this version
     * @return list<string> empty when the layout is sound
     */
    public static function problems(mixed $layout, array $mounts): array
    {
        if ($layout === null || $layout === []) {
            return [];
        }

        if (! is_array($layout) || ! array_is_list($layout)) {
            return ['the layout must be a list of items'];
        }

        $problems = [];
        $count = 0;
        self::check($layout, $mounts, 'layout', 1, $count, $problems);

        if ($count > self::MAX_NODES) {
            $problems[] = 'the layout has '.$count.' items; at most '.self::MAX_NODES.' are allowed';
        }

        $included = self::includes($layout, 1);

        foreach ($mounts as $key => $isRequired) {
            if ($isRequired && ! in_array((string) $key, $included, true)) {
                $problems[] = '"'.$key.'" is a required mount and the layout does not include it';
            }
        }

        return $problems;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @param  array<string, bool>  $mounts
     * @param  list<string>  $problems
     */
    private static function check(array $items, array $mounts, string $at, int $depth, int &$count, array &$problems): void
    {
        if ($depth > self::MAX_DEPTH) {
            $problems[] = $at.' is nested deeper than '.self::MAX_DEPTH.' levels';

            return;
        }

        foreach ($items as $index => $item) {
            $here = $at.'['.$index.']';
            $count++;

            if (! is_array($item) || array_is_list($item)) {
                $problems[] = $here.' must be an object with "label" or "include"';

                continue;
            }

            foreach (array_diff(array_keys($item), ['label', 'link', 'children', 'include']) as $unknown) {
                $problems[] = $here.' has "'.$unknown.'", which is not label, link, children or include';
            }

            $include = $item['include'] ?? null;
            $label = $item['label'] ?? null;

            if ($include !== null) {
                if (! is_string($include) || ! array_key_exists($include, $mounts)) {
                    $problems[] = $here.' includes "'.(is_string($include) ? $include : '?').'", which is not a component mounted on this version';
                }

                continue;
            }

            if (! is_string($label) || trim($label) === '') {
                $problems[] = $here.' has neither "label" nor "include"';
            }

            if (array_key_exists('link', $item) && self::link($item['link']) === null) {
                $problems[] = $here.'.link must be a relative link or an http(s) address';
            }

            $children = $item['children'] ?? null;

            if ($children !== null) {
                if (! is_array($children) || ! array_is_list($children)) {
                    $problems[] = $here.'.children must be a list';
                } else {
                    self::check($children, $mounts, $here.'.children', $depth + 1, $count, $problems);
                }
            }
        }
    }

    /**
     * Every component key a layout includes, at any depth it is read to.
     *
     * @param  array<array-key, mixed>  $items
     * @return list<string>
     */
    private static function includes(array $items, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }

        $keys = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            if (is_string($item['include'] ?? null)) {
                $keys[] = $item['include'];
            } elseif (is_array($item['children'] ?? null)) {
                $keys = [...$keys, ...self::includes($item['children'], $depth + 1)];
            }
        }

        return $keys;
    }

    /**
     * No layout: the mounts in the order the manifest lists them.
     *
     * 🛑 This is the shape a single-component project keeps forever. §8.7.6's
     * two layers are
     * worth their complexity only when there is something to arrange; a
     * project with one component gets its fragment, unwrapped, and no
     * heading it did not ask for.
     *
     * @param  array<string, NavFragment>  $fragments
     * @param  array<string, string>  $roots
     * @return list<NavNode>
     */
    private static function degenerate(array $fragments, array $roots): array
    {
        if (count($fragments) === 1) {
            return array_values($fragments)[0]->nodes;
        }

        $nodes = [];

        foreach ($fragments as $key => $fragment) {
            // A key of digits is an int as an array key, and section() takes a
            // string: every publish of such a version failed (RM-794, B12-21).
            $nodes[] = self::section((string) $key, (string) $key, $fragment, $roots);
        }

        return $nodes;
    }

    /**
     * @param  array<array-key, mixed>  $layout
     * @param  array<string, NavFragment>  $fragments
     * @param  array<string, bool>  $required
     * @param  array<string, string>  $roots
     * @return list<NavNode>
     *
     * @throws CompositionRefused
     */
    private static function spliceList(
        array $layout,
        array $fragments,
        array $required,
        array $roots,
        int $depth,
        int &$budget,
    ): array {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }

        $nodes = [];

        foreach ($layout as $item) {
            if ($budget <= 0) {
                break;
            }

            if (! is_array($item)) {
                continue;
            }

            $include = $item['include'] ?? null;

            if (is_string($include)) {
                foreach (self::resolveInclude($include, $item, $fragments, $required, $roots) as $node) {
                    $budget--;
                    $nodes[] = $node;
                }

                continue;
            }

            $label = $item['label'] ?? null;

            if (! is_string($label)) {
                continue;
            }

            $budget--;
            $children = $item['children'] ?? null;

            $nodes[] = new NavNode(
                self::label($label),
                self::link($item['link'] ?? null),
                is_array($children) ? self::spliceList($children, $fragments, $required, $roots, $depth + 1, $budget) : [],
            );
        }

        return $nodes;
    }

    /**
     * One `{"include": "<component key>"}` placeholder.
     *
     * An include may carry a `label`, in which case the component's nodes
     * become that section's children; without one they are spliced inline,
     * which is how a project puts one component's pages directly under a
     * heading it already wrote.
     *
     * @param  array<array-key, mixed>  $item
     * @param  array<string, NavFragment>  $fragments
     * @param  array<string, bool>  $required
     * @param  array<string, string>  $roots
     * @return list<NavNode>
     *
     * @throws CompositionRefused
     */
    private static function resolveInclude(
        string $key,
        array $item,
        array $fragments,
        array $required,
        array $roots,
    ): array {
        $fragment = $fragments[$key] ?? null;

        if (! $fragment instanceof NavFragment) {
            /*
             * 🛑 An include naming no mounted component fails the publish
             * (RM-563, §8.7.6). Every mounted component has a fragment, empty
             * or not, so a key with none is not mounted at all: a typo, or a
             * mount since removed. It was dropped, and the section went missing
             * from the menu without a word.
             */
            throw CompositionRefused::of(
                CompositionRejection::NavIncludeUnresolvable,
                '"'.$key.'" is included by the layout and is not a component mounted on this version',
            );
        }

        $label = $item['label'] ?? null;

        if (is_string($label)) {
            return [self::section(self::label($label), $key, $fragment, $roots)];
        }

        if ($fragment->isEmpty()) {
            // §8.7.6's "degrades to a labelled section", with the component
            // key as the label: the operator wrote no heading, so the only
            // honest one is the component's own name.
            return [self::section(self::label($key), $key, $fragment, $roots)];
        }

        return $fragment->nodes;
    }

    /**
     * One component's section, under this label.
     *
     * A component with pages is a heading over them. One with none links to its
     * own root, so there is something to open and something to judge. At the
     * version root that is the empty href, as {@see NavFragment} spells it.
     *
     * @param  array<string, string>  $roots
     */
    private static function section(string $label, string $key, NavFragment $fragment, array $roots): NavNode
    {
        if (! $fragment->isEmpty()) {
            return new NavNode($label, null, $fragment->nodes);
        }

        $root = $roots[$key] ?? null;

        return new NavNode($label, $root === null ? null : ($root === '' ? '' : $root.'/'));
    }

    /**
     * A literal link from the layout.
     *
     * Looser than {@see NavFragment}'s href rule, and deliberately: a
     * layout is **operator-written** rather than repository-supplied, and an
     * operator putting "Status page" in the sidebar is pointing somewhere
     * else by definition. `javascript:` and `data:` are still refused,
     * because a link in a project's chrome is one no reader inspects.
     */
    private static function link(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $link = trim($raw);

        if (preg_match('#^(https?:)?//#i', $link) === 1 || ! str_contains($link, ':')) {
            return $link;
        }

        return null;
    }

    private static function label(string $raw): string
    {
        $label = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $raw) ?? $raw);

        return $label === '' ? '—' : mb_strcut($label, 0, NavFragment::MAX_LABEL_BYTES);
    }
}
