<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Redirects;

use App\Serving\VersionUrl;
use App\Versions\VersioningScheme;

/**
 * §8.11.2's six rule types, evaluated; §8.11.3's hop cap, enforced;
 * §8.11.4's evaluation cap, counted.
 *
 * 🛑 **Pure.** No database, no cache, no clock, no configuration read at
 * match time — a {@see RedirectSet} in, a {@see RedirectMatch} or null out.
 * The reason is §8.11.4's "a **fixed deterministic** per-request evaluation
 * cap": determinism is a property of a function, and the way to have it is
 * for the matching to *be* one. It is also what makes the twelve-case table
 * of §17's exit criterion assertable as a table rather than as twelve
 * integration tests.
 */
final readonly class RedirectEngine
{
    /**
     * 🛑 §8.11.3's runtime hop cap.
     *
     * Save-time cycle detection covers the literal rule graph, and that is
     * not everything: two `regex` rules whose outputs feed each other, or a
     * line of templated rules, make a chain no graph over literals can see.
     * Four is generous — longer than that is a rule set nobody understands —
     * and the requirement is that it 404s rather than looping.
     *
     * 🛑 **Four hops is three rewrites.** The loop needs one pass in which
     * nothing matches before it can settle, so a fourth matching rule
     * exhausts the cap with a rule still matching and 404s rather than
     * serving the hop. Said here because "four" reads as four rewrites.
     *
     * 🛑 **AMENDED IN PLACE (2026-12-07) — this is no longer the
     * loop guard.** A single rule whose target fell under its own pattern used
     * to be cited here as the case the cap exists for, and `follow()` now
     * fires each rule at most once instead: the fired set grows strictly over
     * a finite rule list, so server-side looping is impossible by
     * construction and this constant is a latency bound on genuine multi-rule
     * chains. `follow()` carries the reasoning.
     */
    public const int MAX_HOPS = 4;

    /**
     * Follow the rules from one path, up to the hop cap.
     *
     * @param  string  $path  the request path, canonical and root-relative
     * @param  string  $language  the language segment the request carried, for
     *                            `version_agnostic` rules; empty when there is none
     * @param  string  $version  likewise the version segment
     * @param  bool  $forced  which of §8.11.1's two passes this is
     * @param  string  $scheme  §8.6.9's scheme in force, which says which of the
     *                          two segments the path carries
     * @return RedirectMatch|null null when nothing matched, **and** when the
     *                            hop cap was reached — the caller 404s either
     *                            way, which is what §8.11.3 asks for
     */
    public function follow(
        RedirectSet $set,
        string $path,
        string $language = '',
        string $version = '',
        bool $forced = false,
        string $scheme = 'lang_and_version',
    ): ?RedirectMatch {
        if ($set->isEmpty()) {
            return null;
        }

        $rules = $set->pass($forced);

        if ($rules === []) {
            return null;
        }

        $current = $path;
        $seen = [$path => true];
        $budget = RegexGuard::MAX_EVALUATIONS_PER_REQUEST;
        $settled = null;

        /*
         * 🛑 **Each rule fires at most once per request**, and this is the
         * whole of §8.11.3, as amended.
         *
         * A prefix or version-agnostic rule whose target falls **under its own
         * pattern** is the commonest section move there is — `/api/:splat` →
         * `/api/v1/:splat`, "we versioned the API docs", and the shape Read
         * the Docs' own documentation gives as the recipe for redirecting a
         * directory. Re-feeding the result through the same rule turns one
         * rewrite into `/api/v1/v1/v1/…`, four hops, and then a 404: a loop
         * the engine manufactured and then refused.
         *
         * A Read the Docs import shows it from the other end, as its most
         * ordinary redirect failing to resolve. §8.11.3's hop cap is for a chain
         * across **different** rules, A→B→C, and that is untouched — as is the
         * revisited-path check below, which is what catches two regex rules
         * feeding each other. What is excluded is only the rule that has already
         * acted, and a rule that has acted has already moved the path.
         *
         * Firing once is correct for all six kinds rather than a carve-out for
         * two: `exact` cannot match its own target (`SelfRedirect` refuses
         * it), the two URL-style kinds are idempotent, and a single regex
         * feeding itself is the same manufactured loop.
         */
        $fired = [];
        $root = self::versionRoot($scheme, $language, $version);

        for ($hop = 1; $hop <= self::MAX_HOPS; $hop++) {
            $match = $this->once($rules, $current, $root, $budget, $set->regexEnabled, $fired);

            if ($match === null) {
                /*
                 * Nothing matched. Whatever the last move was is the
                 * answer — or there was no move at all, and there is no
                 * redirect.
                 */
                return $settled;
            }

            [$target, $status, $rule, $firedId] = $match;

            $fired[$firedId] = true;

            /*
             * 🛑 A cross-origin target ends the chain immediately. There is
             * nothing to follow — the next request goes to somebody else's
             * server — and matching our own rules against a path on another
             * host would be applying this project's rules to a URL that is
             * not ours.
             */
            if (RedirectTarget::isAbsolute($target)) {
                return RedirectMatch::to($target, $status, $rule, $hop);
            }

            /*
             * 🛑 A revisited path is a loop the literal graph could not
             * see — §8.11.3's second half. Answering null makes the caller
             * 404, which is the requirement: "a runtime chain exceeding the
             * hop cap 404s", and a cycle is a chain that never ends.
             */
            if (isset($seen[$target])) {
                return null;
            }

            $seen[$target] = true;
            $current = $target;
            $settled = RedirectMatch::to($target, $status, $rule, $hop);
        }

        /*
         * The cap was reached with a rule still matching, which means the
         * chain is longer than anybody intended. 404, deliberately, rather
         * than serving the fifth hop: a chain this long is a rule set with
         * a mistake in it, and following it would hide the mistake.
         */
        return null;
    }

    /**
     * One pass over the rules, in position order, first match wins.
     *
     * @param  list<array{id: string, position: int, kind: string, forced: bool, from: string, to: string, status: int}>  $rules
     * @param  string|null  $root  {@see self::versionRoot()}
     * @param  int  $budget  §8.11.4's evaluation cap, decremented by regex rules only
     * @param  bool  $regexEnabled  §8.11.4's kill switch, **as the set was
     *                              built**, not as configuration reads now
     * @param  array<string, true>  $fired  rules that have already acted on this
     *                                      request, keyed by id; see `follow()`
     * @return array{0: string, 1: int, 2: string, 3: string}|null
     */
    private function once(
        array $rules,
        string $path,
        ?string $root,
        int &$budget,
        bool $regexEnabled,
        array $fired = [],
    ): ?array {
        foreach ($rules as $rule) {
            $kind = RedirectKind::tryFrom($rule['kind']);

            if ($kind === null) {
                continue;
            }

            // §8.11.3: a rule that has already acted has already moved the path.
            if (isset($fired[$rule['id']])) {
                continue;
            }

            /*
             * 🛑 Only regex rules spend the budget, and that is the point
             * of the cap being on evaluations rather than on rules. An
             * `exact` match is a string comparison; a thousand of them cost
             * less than one pathological regex. Counting them together
             * would make the cap bite on the cheap rules and leave the
             * expensive ones uncapped.
             */
            if ($kind === RedirectKind::Regex) {
                /*
                 * 🛑 The switch is read from the **set**, not from
                 * configuration, and that is what keeps this class pure.
                 * §8.11.4 asks for "a **fixed deterministic**
                 * per-request evaluation cap", and an earlier draft of
                 * this method called `RegexGuard::enabled()` here — which
                 * reads `config()`, which makes the engine depend on a
                 * container and makes two calls with the same arguments
                 * able to disagree. The set is built once per request from
                 * configuration; the matching is a function of the set.
                 */
                if ($budget <= 0 || ! $regexEnabled) {
                    continue;
                }

                $budget--;
            }

            $target = $this->apply($kind, $rule, $path, $root);

            // RM-524: a target the request filled in is checked as expanded.
            if ($target !== null && ! self::expandsSafely($rule['to'], $target)) {
                continue;
            }

            if ($target !== null) {
                return [$target, $rule['status'], $rule['kind'].'#'.$rule['position'], $rule['id']];
            }
        }

        return null;
    }

    /**
     * @param  array{id: string, position: int, kind: string, forced: bool, from: string, to: string, status: int}  $rule
     */
    private function apply(RedirectKind $kind, array $rule, string $path, ?string $root): ?string
    {
        return match ($kind) {
            RedirectKind::Exact => $path === $rule['from'] ? $rule['to'] : null,
            RedirectKind::Prefix => $this->prefix($rule['from'], $rule['to'], $path),
            RedirectKind::VersionAgnostic => $this->versionAgnostic($rule['from'], $rule['to'], $path, $root),
            RedirectKind::CleanUrl => $this->cleanUrl($rule['from'], $path),
            RedirectKind::HtmlExtension => $this->htmlExtension($rule['from'], $path),
            RedirectKind::Regex => $this->regex($rule['from'], $rule['to'], $path),
        };
    }

    /**
     * `/guide/:splat` → `/handbook/:splat`.
     *
     * 🛑 The pattern's `:splat` is stripped to a prefix and the remainder
     * is substituted into the target. `/guide/` with an empty remainder
     * matches, because a section that moved moved its index page too.
     */
    private function prefix(string $from, string $to, string $path): ?string
    {
        $prefix = str_ends_with($from, ':splat') ? substr($from, 0, -6) : $from;

        if (! str_starts_with($path, $prefix)) {
            return null;
        }

        return str_replace(':splat', substr($path, strlen($prefix)), $to);
    }

    /**
     * What a version-agnostic rule leaves out: the version's own segments, with
     * no trailing slash (§8.6.9).
     *
     * Empty under `single_version`, where a path carries none and the rule
     * matches it as it stands (RM-407). Null when the scheme needs a segment
     * the caller has not got.
     */
    private static function versionRoot(string $scheme, string $language, string $version): ?string
    {
        $needed = match (VersioningScheme::of($scheme)) {
            VersioningScheme::LangAndVersion => [$language, $version],
            VersioningScheme::MultiVersion => [$version],
            VersioningScheme::SingleVersion => [],
        };

        return in_array('', $needed, true) ? null : rtrim(VersionUrl::path('', '', $scheme, $language, $version), '/');
    }

    /**
     * A page — or a section — that moved in every version.
     *
     * 🛑 The pattern is written **without** the version's own segments and
     * the engine supplies what the request carried, so one rule covers every
     * version that exists and every version that will. A request with no
     * version segment has nothing to re-attach and is left alone, rather
     * than being redirected to a path missing its prefix.
     *
     * 🛑 **`:splat`, and §8.11.2 is amended in place to say
     * so.** Read the Docs' *Page* redirect is this type, and its own
     * documentation gives a trailing wildcard as the recommended way to move
     * a directory: `/api/*` → `/api/v1/:splat`, applying to every version.
     * Without a splat here that one rule imports as either a regular
     * expression — which sits behind §8.11.4's installation-wide kill switch,
     * so an operator could turn off URLs that used to work — or as one
     * `prefix` rule per language and version, which is up to a hundred rules
     * for one, goes stale the next time a version is created, and can exhaust
     * `Redirects::MAX_RULES_PER_PROJECT`. A migration that degrades as the
     * project grows is not "a migrating team keeps its URLs" (§8.21).
     *
     * The splat must be **trailing**, which is both what Read the Docs
     * supports ("Prefix and infix wildcards are not supported") and what the
     * prefix matcher above already assumed — a mid-pattern `:splat` was
     * silently treated as a literal and matched nothing. `Redirects` now
     * refuses it at save time rather than storing a rule that cannot fire.
     */
    private function versionAgnostic(string $from, string $to, string $path, ?string $prefix): ?string
    {
        if ($prefix === null) {
            return null;
        }

        if (! str_starts_with($path, $prefix.'/') && $path !== $prefix) {
            return null;
        }

        $within = substr($path, strlen($prefix));
        $within = $within === '' ? '/' : $within;

        /*
         * 🛑 A full address on a verified domain is sent as written (RM-528).
         * Prefixed with the version root, it became `/en/v2https://…`, a 404
         * in every version.
         */
        $root = RedirectTarget::isAbsolute($to) ? '' : $prefix;

        if (! str_ends_with($from, ':splat')) {
            return $within === $from ? $root.$to : null;
        }

        $stem = substr($from, 0, -6);

        if (! str_starts_with($within, $stem)) {
            return null;
        }

        /*
         * The remainder is substituted into the target and the request's own
         * version segments are re-attached in front of it, exactly as the
         * non-splat branch does: the target is written version-relative too,
         * so `/api/:splat` → `/api/v1/:splat` means "under whatever version
         * asked".
         */
        return $root.str_replace(':splat', substr($within, strlen($stem)), $to);
    }

    /**
     * 🛑 §8.11.2 (RM-524): whether a target filled in from the request still
     * goes where its rule said.
     *
     * The template is checked when it is saved, and `:splat` and `$1` are
     * filled in on each request, from the path. `/blog(/.*)` to `/$1` on a
     * project at its host's root turned `/blog/evil.example/login` into
     * `//evil.example/login`, which a browser reads as another host: an open
     * redirect past the verified-domain check, from an accident or on
     * purpose. So a relative template must expand to a path on this host,
     * with no empty segment, which no page here has; and a full address
     * must keep the host its template names. A rule that fails this does
     * not fire, and the request is served as if it had no match.
     *
     * @param  string  $template  the rule's target as saved
     * @param  string  $target  the target as expanded for this request
     */
    private static function expandsSafely(string $template, string $target): bool
    {
        if (RedirectTarget::isAbsolute($target)) {
            $written = parse_url($template, PHP_URL_HOST);
            $sent = parse_url($target, PHP_URL_HOST);

            return is_string($written) && $written !== '' && is_string($sent)
                && strtolower($written) === strtolower($sent)
                && parse_url($template, PHP_URL_SCHEME) === parse_url($target, PHP_URL_SCHEME);
        }

        $path = (string) strtok($target, '?#');

        return ! str_starts_with($target, '//')
            && ! str_contains($target, '\\')
            && ! str_contains($path, '//');
    }

    /**
     * `/a/b.html` → `/a/b/`, under a scope.
     *
     * 🛑 `index.html` is the exception and it is not an edge case: under
     * directory URLs the index of a directory **is** the directory, so
     * `/a/index.html` becomes `/a/` rather than `/a/index/`. Getting this
     * wrong produces a rule that sends every section index to a path that
     * does not exist.
     */
    private function cleanUrl(string $scope, string $path): ?string
    {
        if (! str_starts_with($path, $scope) || ! str_ends_with($path, '.html')) {
            return null;
        }

        $stem = substr($path, 0, -5);

        if (str_ends_with($stem, '/index')) {
            return substr($stem, 0, -5);
        }

        return $stem.'/';
    }

    /** The reverse: `/a/b/` → `/a/b.html`, and `/a/` → `/a/index.html`. */
    private function htmlExtension(string $scope, string $path): ?string
    {
        if (! str_starts_with($path, $scope) || ! str_ends_with($path, '/')) {
            return null;
        }

        $stem = rtrim($path, '/');

        return $stem === '' ? '/index.html' : $stem.'.html';
    }

    /**
     * A PCRE rule, with `$1`-style back-references in the target.
     *
     * The guard has already refused anything that should not run; what is
     * left here is substitution. `preg_replace` is deliberately **not**
     * used: it would re-interpret the target as a replacement expression
     * including `\0` and `$0`, and a target is operator-supplied text that
     * happens to contain a dollar sign more often than anyone expects.
     */
    private function regex(string $pattern, string $target, string $path): ?string
    {
        $captures = RegexGuard::match($pattern, $path);

        if ($captures === null) {
            return null;
        }

        $result = $target;

        /*
         * Highest index first, so `$10` is not eaten by `$1` followed by a
         * literal zero. The same bug in the other direction is why
         * `str_replace` with an array is not used either: it applies its
         * pairs in order and would do exactly that.
         */
        for ($i = count($captures) - 1; $i >= 0; $i--) {
            $result = str_replace('$'.$i, $captures[$i], $result);
        }

        return $result;
    }
}
