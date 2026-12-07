<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

use App\Redirects\RedirectKind;

/**
 * One Read the Docs redirect, and its translation into §8.11.2's six types.
 *
 * ```
 * { "pk": 1, "project": "pip", "from_url": "/docs/", "to_url": "/documentation/",
 *   "type": "page", "http_status": 302, "description": "",
 *   "enabled": true, "force": false, "position": 0 }
 * ```
 *
 * 🛑 **The identifier is `pk`, not `id`.** Every other resource in API v3 uses
 * `id`; redirects use `pk`. Reading `id` here yields null and an importer that
 * de-duplicates on it treats every redirect as the same one.
 *
 * ## 🛑 The mapping, and the two places the names mislead
 *
 * | Read the Docs | DocUp | Why |
 * |---|---|---|
 * | `page` | `version_agnostic` | "redirect a page across all versions"; `from_url` carries no `/<lang>/<version>` prefix |
 * | `page` + trailing `*` | `version_agnostic` with `:splat` | §8.11.2 as amended in Phase 34 |
 * | `exact` | `exact` | "takes into account the full URL (including language and version)" |
 * | `exact` + trailing `*` | `prefix` with `:splat` | the same remainder, the same token |
 * | `html_to_clean_url` | `clean_url` | 🛑 **the names invert** |
 * | `clean_url_to_html` | `html_extension` | 🛑 **and again** |
 *
 * The last two are the trap. Read the Docs names its types for the **journey**
 * — `html_to_clean_url` is "I moved from `/page.html` to `/page/`" — and DocUp
 * names its types for the **destination style**: `clean_url` is the rule that
 * produces `/page/`. So `html_to_clean_url` maps to `clean_url` and
 * `clean_url_to_html` maps to `html_extension`, and a mapping written from the
 * names alone is exactly backwards. Backwards here is silent: every rule still
 * saves, and every redirected URL 404s.
 */
final readonly class RtdRedirect
{
    private function __construct(
        public ?int $pk,
        public string $type,
        public string $fromUrl,
        public string $toUrl,
        public int $httpStatus,
        public int $position,
        public bool $forced,
        public bool $enabled,
        public ?string $description,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws PortabilityRefused when the payload is not a redirect
     */
    public static function fromApi(array $payload): self
    {
        $type = $payload['type'] ?? null;

        if (! is_string($type) || trim($type) === '') {
            throw PortabilityRefused::of(
                PortabilityRejection::SourceMalformed,
                'a redirect with no type',
            );
        }

        $status = $payload['http_status'] ?? null;
        $position = $payload['position'] ?? null;

        return new self(
            pk: is_int($payload['pk'] ?? null) ? $payload['pk'] : null,
            type: trim($type),
            fromUrl: self::path($payload['from_url'] ?? null),
            toUrl: is_string($payload['to_url'] ?? null) ? trim((string) $payload['to_url']) : '',
            /*
             * Read the Docs permits 301 and 302 and defaults to 302. An
             * out-of-range value is normalised to 302 rather than refused:
             * §8.11.2 accepts four statuses and a redirect with a strange one
             * is still a URL worth keeping alive.
             */
            httpStatus: in_array($status, [301, 302, 307, 308], true) ? (int) $status : 302,
            position: is_int($position) ? $position : 0,
            forced: ($payload['force'] ?? false) === true,
            enabled: ($payload['enabled'] ?? true) === true,
            description: is_string($payload['description'] ?? null) && trim((string) $payload['description']) !== ''
                ? mb_substr(trim((string) $payload['description']), 0, 255)
                : null,
        );
    }

    /**
     * This redirect as §8.11.2 rules, or an empty list where it cannot be one.
     *
     * 🛑 A **list**, because §8.21.2's "preserve URL compatibility" needs two
     * rules for one source rule in the commonest case. Read the Docs matches a
     * wildcard-free redirect "with or without a trailing slash, e.g. `/install`
     * matches `/install` and `/install/`", and DocUp's `exact` is matched byte
     * for byte — so importing one rule leaves half the traffic 404ing, and the
     * half that breaks is the half with the slash, which is what a reader's
     * browser produces from a directory link.
     *
     * @return list<MappedRedirect>
     */
    public function toDocup(): array
    {
        $kind = $this->kindOf();

        if ($kind === null) {
            return [];
        }

        if ($kind->derivesTarget()) {
            /*
             * The two URL-style kinds take a **scope**, not a destination, and
             * Read the Docs gives them neither `from_url` nor `to_url`. The
             * scope is the whole project, which is what Read the Docs applies
             * them to.
             */
            return [new MappedRedirect(
                kind: $kind,
                from: '/',
                to: '/',
                status: $this->httpStatus,
                forced: $this->forced,
                description: $this->description,
            )];
        }

        if ($this->fromUrl === '' || $this->toUrl === '') {
            return [];
        }

        if (str_ends_with($this->fromUrl, '*')) {
            return [new MappedRedirect(
                kind: $kind,
                from: substr($this->fromUrl, 0, -1).':splat',
                to: $this->toUrl,
                status: $this->httpStatus,
                forced: $this->forced,
                description: $this->description,
                note: $this->widensAcrossLanguages()
                    ? 'imported as version-agnostic, which is also language-agnostic; forced, so it '
                        .'will fire for other languages of this project where Read the Docs would not'
                    : null,
            )];
        }

        $rules = [new MappedRedirect(
            kind: $kind,
            from: $this->fromUrl,
            to: $this->toUrl,
            status: $this->httpStatus,
            forced: $this->forced,
            description: $this->description,
            note: $this->widensAcrossLanguages()
                ? 'imported as version-agnostic, which is also language-agnostic; forced, so it '
                    .'will fire for other languages of this project where Read the Docs would not'
                : null,
        )];

        $variant = $this->slashVariantOf($this->fromUrl);

        if ($variant !== null) {
            $rules[] = new MappedRedirect(
                kind: $kind,
                from: $variant,
                to: $this->toUrl,
                status: $this->httpStatus,
                forced: $this->forced,
                description: $this->description,
                note: 'the trailing-slash form of the rule above; Read the Docs matches a '
                    .'wildcard-free redirect with and without the slash, and §8.11.2 `exact` is '
                    .'matched byte for byte',
            );
        }

        return $rules;
    }

    /** The reason this redirect produced no rule, for the import report. */
    public function reasonUnimportable(): string
    {
        if ($this->kindOf() === null) {
            return 'Read the Docs redirect type "'.$this->type.'" has no §8.11.2 equivalent';
        }

        return 'the rule carries no from_url or to_url';
    }

    /**
     * §8.11.2's type for this one, or null where there is none.
     *
     * 🛑 An exhaustive `match` with a `default`, deliberately: Read the Docs'
     * four current types are the four arms, and anything else — a type added
     * upstream, or one of the legacy `sphinx_*` names from before the v3
     * vocabulary settled — falls to null and is **reported**, not guessed. A
     * guessed redirect type is a rule that saves and sends readers to the
     * wrong place.
     */
    private function kindOf(): ?RedirectKind
    {
        return match ($this->type) {
            'page' => RedirectKind::VersionAgnostic,
            'exact' => str_ends_with($this->fromUrl, '*') ? RedirectKind::Prefix : RedirectKind::Exact,
            'html_to_clean_url' => RedirectKind::CleanUrl,
            'clean_url_to_html' => RedirectKind::HtmlExtension,
            default => null,
        };
    }

    /**
     * Whether importing this rule widens it across languages observably.
     *
     * 🛑 Only a **forced** page rule qualifies, and §8.11.1 is why: unforced
     * rules are evaluated after the existence probe, so a translated page that
     * exists is never redirected away from and the widening cannot be
     * observed. A forced rule fires before the probe, and a Read the Docs page
     * redirect explicitly does not apply to translations.
     */
    private function widensAcrossLanguages(): bool
    {
        return $this->type === 'page' && $this->forced;
    }

    /**
     * The other spelling of a path's trailing slash, or null where there is none.
     *
     * 🛑 Not emitted for something that looks like a file. Read the Docs'
     * "with or without a trailing slash" is written about `/install`; applying
     * it to `/example.html` produces `/example.html/`, a rule no browser will
     * ever request, and §8.11's per-project cap is 500. A dot in the last
     * segment is the test, which is the same heuristic §8.11.5's clean-URL
     * handling uses.
     */
    private function slashVariantOf(string $path): ?string
    {
        if ($path === '/') {
            return null;
        }

        if (str_ends_with($path, '/')) {
            return rtrim($path, '/');
        }

        $last = substr($path, (int) strrpos($path, '/') + 1);

        return str_contains($last, '.') ? null : $path.'/';
    }

    private static function path(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return '';
        }

        // Read the Docs stores these root-relative; a leading slash is assumed
        // rather than required, because its dashboard accepts both.
        return str_starts_with($trimmed, '/') ? $trimmed : '/'.$trimmed;
    }
}
