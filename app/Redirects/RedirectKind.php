<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Redirects;

/**
 * §8.11.2's six rule types.
 *
 * > "Rule types MUST include exact, prefix with `:splat`, version-agnostic
 * > page, clean-URL, HTML-extension and regular expression, with status codes
 * > 301, 302, 307 and 308 and explicit ordering. (Read the Docs supports only
 * > 301/302.)"
 *
 * 🛑 The six are not six syntaxes for one idea. Four of them exist because the
 * same reorganisation looks different depending on **which axis moved**:
 *
 *   - a page moved                     → `exact`
 *   - a section moved                  → `prefix`, with `:splat`
 *   - a page moved in **every** version → `version_agnostic`
 *   - the generator's URL style changed → `clean_url` / `html_extension`
 *
 * An operator who has only `exact` and `regex` — which is roughly Read the
 * Docs — writes the third as one rule per version and the fourth as a regex,
 * and both go stale the next time a version is added.
 */
enum RedirectKind: string
{
    /** One path to one path. The whole of it, matched byte for byte. */
    case Exact = 'exact';

    /**
     * A path prefix, with the remainder available to the target as `:splat`.
     *
     * `/guide/:splat` → `/handbook/:splat` moves a section and keeps every
     * page under it. The splat is the rest of the path including nothing:
     * `/guide/` itself matches with an empty splat.
     */
    case Prefix = 'prefix';

    /**
     * A page — or, with a trailing `:splat`, a section — that moved in
     * **every** version at once.
     *
     * The pattern and the target are written without the language and
     * version segments, and the engine supplies the ones the request
     * carried. One rule covers `/en/v1/`, `/en/v2/` and `/ja/latest/`, and
     * goes on covering `/en/v3/` the day it exists.
     *
     * 🛑 **CORRECTED IN PLACE (Phase 34, 2026-12-07).** ~~This is the type
     * Read the Docs has no equivalent of~~ — it is not. Read the Docs' *Page*
     * redirect is exactly this type: its own documentation says "Page
     * Redirects let you redirect a page across all versions of your
     * documentation" and "`From URL` doesn't need to include the
     * `/<language>/<version>` prefix". §20.5's shim table already lists
     * `/page/<filename>` as a Read the Docs compatibility surface, so this
     * document knew; the comment did not. **What the error would have cost:**
     * it is the comment an importer author reads while deciding what `page`
     * maps to, and believing it means mapping Read the Docs' commonest
     * redirect type onto `exact` — one rule per version, every one of them
     * stale the next time a version is created.
     *
     * 🛑 **One genuine difference remains and it is the opposite way round:**
     * a Read the Docs page redirect is version-agnostic but **not**
     * language-agnostic ("Page redirects don't apply to translations … which
     * need their own redirect rules"), while this type is both. Since each
     * Read the Docs translation is a separate *project* whose versions become
     * **languages** of one DocUp project (§8.6.12), an imported page redirect
     * is therefore *widened* across languages. For an unforced rule that is
     * invisible: §8.11.1 evaluates unforced rules only after the existence
     * probe, so a translated page that exists is never redirected away from.
     * For a `forced` rule it is a real behaviour change, which is why the
     * importer reports those rather than importing them silently.
     *
     * This is still the type a real reorganisation needs most: a
     * documentation set that renames a page renames it everywhere, and a
     * per-version rule set is a thing somebody has to remember to extend.
     */
    case VersionAgnostic = 'version_agnostic';

    /**
     * `/a/b.html` → `/a/b/`, for a project that switched its generator to
     * directory URLs.
     *
     * The pattern is a scope — a path prefix the rule applies under, or `/`
     * for the whole project — and the target is computed, not written.
     */
    case CleanUrl = 'clean_url';

    /** The reverse: `/a/b/` → `/a/b.html`, for a project that switched away. */
    case HtmlExtension = 'html_extension';

    /**
     * A PCRE pattern, with `$1`-style back-references in the target.
     *
     * 🛑 Contained by {@see RegexGuard}, and §8.11.4 explains at length why
     * the containment is six separate controls rather than a timeout.
     */
    case Regex = 'regex';

    /**
     * Whether this kind's pattern may end in `:splat`.
     *
     * 🛑 Two kinds, asked here rather than compared at each call site, which
     * is the device this build keeps having to reach for: `Redirects` asks
     * twice — once to refuse a splat where there is no remainder, once to
     * refuse a target that drops one — and before Phase 34 both were written
     * as `=== self::Prefix`. Adding the second kind at one of the two call
     * sites and not the other would have stored a version-agnostic section
     * rule whose target silently discarded the remainder, sending every page
     * under the section to one page.
     */
    public function carriesSplat(): bool
    {
        return $this === self::Prefix || $this === self::VersionAgnostic;
    }

    /**
     * Whether this kind computes its target rather than being given one.
     *
     * The two URL-style rules take a scope and derive the target from the
     * request, so a `to_target` for them is a scope marker and not a
     * destination. Asked here so no call site has to remember.
     */
    public function derivesTarget(): bool
    {
        return $this === self::CleanUrl || $this === self::HtmlExtension;
    }

    /**
     * Whether this kind's pattern and target omit the `{lang}/{version}`
     * segments, which the engine then supplies from the request.
     */
    public function isVersionRelative(): bool
    {
        return $this === self::VersionAgnostic;
    }
}
