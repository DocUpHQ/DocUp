<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Branding;

use App\Docs\GeneratedBlocks;

/**
 * 🛑 §8.14.1's closed registry: forty-five typed tokens, and no others.
 *
 * > "Branding MUST be a **closed registry of typed design tokens** cascading
 * > installation → organisation → project → domain mount, with per-path locking
 * > at any level, roughly 45 tokens defined in a table, plugin-extendable,
 * > **unknown keys rejected**."
 *
 * §17 makes this phase "where the list becomes real", so the list is here and
 * the operator documentation's table is rendered from it by
 * `php artisan docup:branding-table`. One source, two readers.
 *
 * ## 🛑 Closed means a key the registry does not define is refused
 *
 * Not ignored, not stored for later: refused, with
 * {@see TokenRejection::UnknownToken}, because a config key nothing reads is a
 * key an operator believes is doing something. A theme that silently dropped
 * `colour.brand.primary`
 * (British spelling, wrong key) would be a theme that saved cleanly and
 * changed nothing, and the operator would go looking in the CSS.
 *
 * ## 🛑 Why the count matters
 *
 * "Roughly 45" is a budget, not a target. Every token is a column in the
 * operator's mental model, a row in the documentation table, a value the
 * §8.14.5 contrast gate may have to reason about, and a property the §8.15.9
 * Read the Docs mapping has to find a counterpart for. Forty-five covers
 * §8.14.7's enumerated surfaces; ninety would cover them twice and be
 * abandoned halfway through by every operator who met it.
 *
 * The honest trade is recorded where it was made: light and dark are **one**
 * token with two values ({@see BrandingToken::$dark}), not two tokens. Nineteen
 * paired colours would otherwise be thirty-eight entries, and §8.14.7's
 * "explicit pairs" would have been chosen for the wrong reason.
 *
 * ## 🛑 Plugin-extendable, and what that does not mean
 *
 * {@see self::extend()} admits further tokens at boot, which is what §8.14.1's
 * "plugin-extendable" asks for. It refuses a name the core registry already
 * holds and it refuses a name outside the `x-` prefix — so a plugin can add
 * `x-acme.callout.surface` and cannot redefine `color.text.primary`. A plugin
 * that could overwrite a core token could move the contrast gate's own inputs.
 *
 * ## What is deliberately absent
 *
 * - **Raw HTML of any kind.** §8.14.8 admits installation-scope raw head HTML
 *   behind an unsafe flag; it is not a token, it lives on
 *   {@see Chrome\ChromeContent} where the flag and the scope check are, and the
 *   registry stays safe by construction rather than by one exception.
 * - **Per-project custom CSS** (§8.14.9). §18.22's assumption — that a CSS
 *   parser exists which is "bounded in time and memory against malformed and
 *   deeply nested input" and whose "serialiser never re-emits constructs the
 *   filter dropped" — is unverified, and its pre-decided consequence is "Ship
 *   the token system alone. Custom CSS is off by default and is the only
 *   feature depending on it, so this is a feature drop, not a redesign."
 *   §17's Phase 27 deliverables do not name it. This is that drop, taken
 *   deliberately rather than by omission.
 */
final class TokenRegistry
{
    /** The prefix a plugin's token name must carry. */
    public const EXTENSION_PREFIX = 'x-';

    /**
     * Tokens added by a plugin at boot.
     *
     * @var array<string, BrandingToken>
     */
    private static array $extensions = [];

    /**
     * @var array<string, BrandingToken>|null
     */
    private static ?array $cache = null;

    /**
     * Every token, keyed by name, in documentation order.
     *
     * @return array<string, BrandingToken>
     */
    public static function all(): array
    {
        if (self::$cache === null) {
            $tokens = [];

            foreach (self::core() as $token) {
                $tokens[$token->name] = $token;
            }

            self::$cache = $tokens;
        }

        return [...self::$cache, ...self::$extensions];
    }

    /** Whether a name is in the registry. §8.14.1's "unknown keys rejected". */
    public static function has(string $name): bool
    {
        return array_key_exists($name, self::all());
    }

    /**
     * One token, or a refusal.
     *
     * @throws TokenRefused when the registry does not define `$name`
     */
    public static function get(string $name): BrandingToken
    {
        $token = self::all()[$name] ?? null;

        if (! $token instanceof BrandingToken) {
            throw TokenRefused::of(
                TokenRejection::UnknownToken,
                $name,
                'the branding registry is closed; see the token table in the operator guide',
            );
        }

        return $token;
    }

    /**
     * The names, in registry order.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::all());
    }

    /**
     * The tokens of one group, for the documentation table.
     *
     * @return list<BrandingToken>
     */
    public static function group(string $group): array
    {
        return array_values(array_filter(
            self::all(),
            static fn (BrandingToken $token): bool => $token->group === $group,
        ));
    }

    /**
     * The groups, in registry order.
     *
     * @return list<string>
     */
    public static function groups(): array
    {
        $groups = [];

        foreach (self::all() as $token) {
            if (! in_array($token->group, $groups, true)) {
                $groups[] = $token->group;
            }
        }

        return $groups;
    }

    /**
     * Register a plugin's token.
     *
     * @throws TokenRefused when the name collides with a core token or lacks
     *                      the {@see self::EXTENSION_PREFIX}
     */
    public static function extend(BrandingToken $token): void
    {
        if (! str_starts_with($token->name, self::EXTENSION_PREFIX)) {
            throw TokenRefused::of(
                TokenRejection::UnknownToken,
                $token->name,
                'a plugin token name must begin with '.self::EXTENSION_PREFIX,
            );
        }

        if (array_key_exists($token->name, self::$cache ?? self::all())) {
            throw TokenRefused::of(TokenRejection::UnknownToken, $token->name, 'already defined by the core registry');
        }

        self::$extensions[$token->name] = $token;
    }

    /** For tests: forget plugin tokens. */
    public static function forgetExtensions(): void
    {
        self::$extensions = [];
    }

    /**
     * 🛑 §17's deliverable: "the ~45-token registry itself, **published as a
     * table in the operator documentation** with each token's name, type,
     * grammar and cascade level".
     *
     * Rendered from the registry and filled into `docs/operator/docs/branding.md`
     * by `docup:docs:render`, whose `--check` mode CI runs. The alternative is
     * a hand-written table beside a registry in code, which is two registries
     * — and {@see GeneratedBlocks} records what that already cost
     * this project once: §8.7.13's matrix was prose, and it had drifted.
     *
     * The columns are §17's four, plus the default — because the first question
     * an operator asks about a token is what it is now, and the second is what
     * it may be.
     */
    public static function toMarkdown(): string
    {
        $lines = [];

        foreach (self::groups() as $group) {
            $lines[] = '### '.$group;
            $lines[] = '';
            $lines[] = '| Token | Type | Grammar | Cascade level | Default (light / dark) |';
            $lines[] = '|---|---|---|---|---|';

            foreach (self::group($group) as $token) {
                $default = $token->type === TokenType::Asset
                    ? '_none until uploaded_'
                    : self::defaultCell($token);

                $lines[] = sprintf(
                    '| `%s` | %s | %s | %s | %s |',
                    $token->name,
                    $token->type->value,
                    self::grammarCell($token),
                    $token->levelLabel(),
                    $default,
                );
            }

            $lines[] = '';

            foreach (self::group($group) as $token) {
                if ($token->purpose !== '') {
                    $lines[] = sprintf('- `%s` — %s', $token->name, $token->purpose);
                }
            }

            $lines[] = '';
        }

        $lines[] = sprintf(
            // §8.14.1 budgets "roughly 45", and `BrandingArchitectureTest` asserts the count.
            '**%d tokens.** A test holds the count, so adding one is a deliberate decision. Every token '
            .'is a row in this table, a value the contrast check may have to judge, and a property a '
            .'theme moved from elsewhere has to find a match for.',
            count(self::all()),
        );

        return implode("\n", $lines);
    }

    /** The grammar column, with the token's own bounds where it has them. */
    private static function grammarCell(BrandingToken $token): string
    {
        $grammar = $token->type->grammar();

        if ($token->options !== []) {
            return '`'.implode('` / `', $token->options).'`';
        }

        if ($token->type === TokenType::Text) {
            return $grammar.sprintf(' (≤ %d characters)', $token->maxLength);
        }

        if ($token->type === TokenType::Length && $token->units !== []) {
            return sprintf(
                'a number from %s to %s in `%s`%s',
                self::number($token->minimum),
                self::number($token->maximum),
                implode('`, `', $token->units),
                $token->minimum > 0.0 ? '' : '; bare `0`',
            );
        }

        if (in_array($token->type, [TokenType::Length, TokenType::Ratio, TokenType::Count], true)) {
            return $grammar.sprintf(' (%s–%s)', self::number($token->minimum), self::number($token->maximum));
        }

        if ($token->type === TokenType::Asset && $token->assetKind !== null) {
            return sprintf('a `%s` asset id', $token->assetKind);
        }

        return $grammar;
    }

    private static function defaultCell(BrandingToken $token): string
    {
        if ($token->default === '') {
            return '_unset_';
        }

        return $token->isPaired()
            ? sprintf('`%s` / `%s`', $token->default, (string) $token->dark)
            : sprintf('`%s`', $token->default);
    }

    private static function number(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');

        return $text === '' ? '0' : $text;
    }

    /**
     * The forty-five.
     *
     * 🛑 **The defaults are a theme that passes §8.14.5's own gate**, asserted
     * by `ContrastGateTest::test_the_default_theme_passes_every_pair_in_both_schemes()`. A shipped default that only warned would
     * teach every operator that the warning is decoration — the same failure
     * ADR 0002 names for injection warnings, where "every Antora site warns on
     * every build forever and operators learn to ignore injection warnings".
     *
     * @return list<BrandingToken>
     */
    private static function core(): array
    {
        return [
            ...self::identity(),
            ...self::surfaces(),
            ...self::text(),
            ...self::brandAndState(),
            ...self::code(),
            ...self::typography(),
            ...self::shapeAndSpace(),
            ...self::layoutAndChrome(),
            ...self::schemeAndBehaviour(),
            ...self::security(),
        ];
    }

    /**
     * Identity: the wordmark, the light and dark logos, the favicon and the
     * social card.
     *
     * @return list<BrandingToken>
     */
    private static function identity(): array
    {
        return [
            new BrandingToken(
                name: 'brand.name',
                type: TokenType::Text,
                group: 'Identity',
                default: 'DocUp',
                purpose: 'The wordmark, used wherever no logo asset is set and as the logo’s alt text.',
                maxLength: 60,
            ),
            new BrandingToken(
                name: 'asset.logo',
                type: TokenType::Asset,
                group: 'Identity',
                default: '',
                purpose: 'The light-scheme logo. Rendered via `<img src>` from the asset host.',
                assetKind: 'logo',
            ),
            new BrandingToken(
                name: 'asset.logo.dark',
                type: TokenType::Asset,
                group: 'Identity',
                default: '',
                purpose: 'The dark-scheme logo. Falls back to `asset.logo` when unset.',
                assetKind: 'logo',
            ),
            new BrandingToken(
                name: 'asset.favicon',
                type: TokenType::Asset,
                group: 'Identity',
                default: '',
                purpose: 'The favicon, re-encoded to PNG at ingest.',
                assetKind: 'favicon',
            ),
            new BrandingToken(
                name: 'asset.social.card',
                type: TokenType::Asset,
                group: 'Identity',
                default: '',
                purpose: 'The Open Graph and social card image.',
                assetKind: 'social_card',
            ),
        ];
    }

    /**
     * Surfaces: the page, raised and sunken surfaces, the two borders and the
     * focus ring.
     *
     * @return list<BrandingToken>
     */
    private static function surfaces(): array
    {
        return [
            new BrandingToken(
                name: 'color.surface.page',
                type: TokenType::Colour,
                group: 'Surfaces',
                default: '#ffffff',
                dark: '#0b0e14',
                purpose: 'The page background, and the backdrop every text pair in the contrast matrix is judged against.',
            ),
            new BrandingToken(
                name: 'color.surface.raised',
                type: TokenType::Colour,
                group: 'Surfaces',
                default: '#f6f7f9',
                dark: '#141a23',
                purpose: 'Cards, the header and the flyout.',
            ),
            new BrandingToken(
                name: 'color.surface.sunken',
                type: TokenType::Colour,
                group: 'Surfaces',
                default: '#eceef2',
                dark: '#05080c',
                purpose: 'Wells and inset regions.',
            ),
            new BrandingToken(
                name: 'color.border.subtle',
                type: TokenType::Colour,
                group: 'Surfaces',
                default: '#dfe3e8',
                dark: '#242c38',
                purpose: 'Dividers that separate without being seen.',
            ),
            new BrandingToken(
                name: 'color.border.strong',
                type: TokenType::Colour,
                group: 'Surfaces',
                /*
                 * 🛑 Darker than it looks like it needs to be, with the
                 * headroom deliberate. This is a **non-text** pair, so
                 * §8.14.5's 3:1 is both its warning line and its refusal
                 * floor — a default that measured 3.04:1 would be refused by
                 * the first organisation that tinted the page background a
                 * shade. Measured at 4.05:1 light and 4.20:1 dark.
                 */
                default: '#767f8c',
                dark: '#6b7687',
                purpose: 'Control outlines. Judged as a non-text pair at WCAG 1.4.11’s 3:1.',
            ),
            new BrandingToken(
                name: 'color.focus.ring',
                type: TokenType::Colour,
                group: 'Surfaces',
                default: '#0b5cd5',
                dark: '#79b8ff',
                purpose: '🛑 The focus indicator. DocUp meets WCAG 2.2 AA, so a visible focus indicator is a requirement, not a preference.',
            ),
        ];
    }

    /**
     * Text: the primary, secondary and inverse text colours, and links.
     *
     * @return list<BrandingToken>
     */
    private static function text(): array
    {
        return [
            new BrandingToken(
                name: 'color.text.primary',
                type: TokenType::Colour,
                group: 'Text',
                default: '#16191f',
                dark: '#e7eaf0',
                purpose: 'Body copy.',
            ),
            new BrandingToken(
                name: 'color.text.secondary',
                type: TokenType::Colour,
                group: 'Text',
                default: '#4b5563',
                dark: '#a9b2c1',
                purpose: 'Metadata and captions. Still held to 4.5:1 — small text is where a muted palette fails readers.',
            ),
            new BrandingToken(
                name: 'color.text.inverse',
                type: TokenType::Colour,
                group: 'Text',
                default: '#ffffff',
                dark: '#0b0e14',
                purpose: 'Text on an accent fill.',
            ),
            new BrandingToken(
                name: 'color.text.link',
                type: TokenType::Colour,
                group: 'Text',
                default: '#0b5cd5',
                dark: '#79b8ff',
                purpose: 'Links in chrome.',
            ),
        ];
    }

    /**
     * Brand and state: the brand colour, the text on it and the accent; then
     * success, warning and danger.
     *
     * @return list<BrandingToken>
     */
    private static function brandAndState(): array
    {
        return [
            new BrandingToken(
                name: 'color.brand.primary',
                type: TokenType::Colour,
                group: 'Brand and state',
                default: '#0b5cd5',
                dark: '#4d93ff',
                purpose: 'Primary fills and the active state.',
            ),
            new BrandingToken(
                name: 'color.brand.on-primary',
                type: TokenType::Colour,
                group: 'Brand and state',
                default: '#ffffff',
                dark: '#06111f',
                purpose: 'Text on `color.brand.primary`. Its own token because deriving it is how a button ends up unreadable.',
            ),
            new BrandingToken(
                name: 'color.brand.accent',
                type: TokenType::Colour,
                group: 'Brand and state',
                default: '#a21f6b',
                dark: '#f58ac2',
                purpose: 'The secondary brand fill.',
            ),
            new BrandingToken(
                name: 'color.state.success',
                type: TokenType::Colour,
                group: 'Brand and state',
                default: '#0f6b35',
                dark: '#5bd98d',
                purpose: 'A build that passed, a verified domain.',
            ),
            new BrandingToken(
                name: 'color.state.warning',
                type: TokenType::Colour,
                group: 'Brand and state',
                default: '#8a4b00',
                dark: '#e8a33d',
                purpose: 'A degraded binding, a stale version notice.',
            ),
            new BrandingToken(
                name: 'color.state.danger',
                type: TokenType::Colour,
                group: 'Brand and state',
                default: '#b3261e',
                dark: '#ff8f85',
                purpose: 'A failed build, a refusal.',
            ),
        ];
    }

    /**
     * Code: the code block's surface and text.
     *
     * @return list<BrandingToken>
     */
    private static function code(): array
    {
        return [
            new BrandingToken(
                name: 'color.code.surface',
                type: TokenType::Colour,
                group: 'Code',
                default: '#f3f4f6',
                dark: '#10151d',
                purpose: 'The background of chrome’s own code spans. A generator styles its own blocks.',
            ),
            new BrandingToken(
                name: 'color.code.text',
                type: TokenType::Colour,
                group: 'Code',
                default: '#16191f',
                dark: '#e7eaf0',
                purpose: 'Monospace text on `color.code.surface`.',
            ),
        ];
    }

    /**
     * Typography: the body, heading and monospace families, the root size, the
     * heading weight and the body's line height.
     *
     * @return list<BrandingToken>
     */
    private static function typography(): array
    {
        return [
            new BrandingToken(
                name: 'font.body',
                type: TokenType::FontStack,
                group: 'Typography',
                default: 'system-ui, sans-serif',
                purpose: 'Body text. 🛑 Catalogue names or `asset:<id>` only — DocUp never fetches a remote font.',
            ),
            new BrandingToken(
                name: 'font.heading',
                type: TokenType::FontStack,
                group: 'Typography',
                default: 'system-ui, sans-serif',
                purpose: 'Headings.',
            ),
            new BrandingToken(
                name: 'font.mono',
                type: TokenType::FontStack,
                group: 'Typography',
                default: 'ui-monospace, monospace',
                purpose: 'Code and identifiers.',
            ),
            new BrandingToken(
                name: 'font.size.root',
                type: TokenType::Length,
                group: 'Typography',
                default: '16px',
                purpose: 'The root font size every `rem` is relative to.',
                minimum: 12,
                maximum: 24,
                units: ['px'],
            ),
            new BrandingToken(
                name: 'font.weight.heading',
                type: TokenType::Count,
                group: 'Typography',
                default: '650',
                purpose: 'Heading weight, as a variable-font axis value.',
                minimum: 100,
                maximum: 900,
            ),
            new BrandingToken(
                name: 'font.line-height.body',
                type: TokenType::Ratio,
                group: 'Typography',
                default: '1.6',
                purpose: '🛑 Unitless, so it scales when a reader enlarges the text (WCAG 2.2 SC 1.4.12).',
                minimum: 1.0,
                maximum: 2.5,
            ),
        ];
    }

    /**
     * Shape and space: the two corner radii, the spacing unit and the border
     * width.
     *
     * @return list<BrandingToken>
     */
    private static function shapeAndSpace(): array
    {
        return [
            new BrandingToken(
                name: 'radius.small',
                type: TokenType::Length,
                group: 'Shape and space',
                default: '4px',
                purpose: 'Inputs, badges and tags.',
                minimum: 0,
                maximum: 24,
                units: ['px'],
            ),
            new BrandingToken(
                name: 'radius.medium',
                type: TokenType::Length,
                group: 'Shape and space',
                default: '8px',
                purpose: 'Cards, the flyout and modals.',
                minimum: 0,
                maximum: 48,
                units: ['px'],
            ),
            new BrandingToken(
                name: 'space.unit',
                type: TokenType::Length,
                group: 'Shape and space',
                default: '4px',
                purpose: 'The spacing step every chrome gap is a multiple of.',
                minimum: 2,
                maximum: 16,
                units: ['px'],
            ),
            new BrandingToken(
                name: 'border.width',
                type: TokenType::Length,
                group: 'Shape and space',
                default: '1px',
                purpose: 'Default border thickness.',
                minimum: 0,
                maximum: 8,
                units: ['px'],
            ),
        ];
    }

    /**
     * Layout and chrome: the content and sidebar widths, and how the header,
     * sidebar and footer sit.
     *
     * @return list<BrandingToken>
     */
    private static function layoutAndChrome(): array
    {
        return [
            new BrandingToken(
                name: 'layout.content.width',
                type: TokenType::Length,
                group: 'Layout and chrome',
                default: '48rem',
                purpose: 'The measure chrome’s own text columns are capped at.',
                minimum: 20,
                maximum: 120,
                units: ['rem', 'em', 'ch'],
            ),
            new BrandingToken(
                name: 'layout.sidebar.width',
                type: TokenType::Length,
                group: 'Layout and chrome',
                default: '18rem',
                purpose: 'The navigation column’s width.',
                minimum: 10,
                maximum: 32,
                units: ['rem', 'em'],
            ),
            new BrandingToken(
                name: 'chrome.header.style',
                type: TokenType::Option,
                group: 'Layout and chrome',
                default: 'bordered',
                purpose: 'How the header separates from the page.',
                options: ['solid', 'bordered', 'transparent'],
            ),
            new BrandingToken(
                name: 'chrome.header.sticky',
                type: TokenType::Flag,
                group: 'Layout and chrome',
                default: 'true',
                purpose: 'Whether the header stays on screen while the reader scrolls.',
            ),
            new BrandingToken(
                name: 'chrome.sidebar.position',
                type: TokenType::Option,
                group: 'Layout and chrome',
                default: 'start',
                purpose: '🛑 `start` or `end`, not left or right, because the sides swap in a right-to-left language.',
                options: ['start', 'end', 'none'],
            ),
            new BrandingToken(
                name: 'chrome.footer.style',
                type: TokenType::Option,
                group: 'Layout and chrome',
                default: 'bordered',
                purpose: 'How the footer separates from the page.',
                options: ['solid', 'bordered', 'minimal'],
            ),
            /*
             * 🛑 There is no `chrome.density` token, and the omission is the
             * one worth recording: the registry had one and it was dropped
             * when the count came out at forty-six. `space.unit` already **is**
             * the density control — every chrome gap is a multiple of it — so a
             * second token that multiplied the first would have been two ways
             * to say one thing, in a registry whose budget §8.14.1 fixes at
             * "roughly 45". The forty-sixth token has to earn its place against
             * that, and this one could not.
             */
        ];
    }

    /**
     * Scheme and behaviour: the default colour scheme and its toggle, motion,
     * and the version banner.
     *
     * @return list<BrandingToken>
     */
    private static function schemeAndBehaviour(): array
    {
        return [
            new BrandingToken(
                name: 'scheme.default',
                type: TokenType::Option,
                group: 'Scheme and behaviour',
                default: 'system',
                deepest: CascadeLevel::Version,
                purpose: '🛑 One of the two tokens a **version** can set. DocUp reconciles it with the reader’s `prefers-color-scheme` setting.',
                options: ['light', 'dark', 'system'],
            ),
            new BrandingToken(
                name: 'scheme.toggle',
                type: TokenType::Flag,
                group: 'Scheme and behaviour',
                default: 'true',
                purpose: 'Whether chrome offers the reader a scheme switch.',
            ),
            new BrandingToken(
                name: 'motion.allow',
                type: TokenType::Flag,
                group: 'Scheme and behaviour',
                default: 'true',
                purpose: 'False suppresses chrome animation for every reader. `prefers-reduced-motion` is honoured regardless.',
            ),
            new BrandingToken(
                name: 'banner.text',
                type: TokenType::Text,
                group: 'Scheme and behaviour',
                default: '',
                deepest: CascadeLevel::Version,
                purpose: '🛑 The other token a version can set. Plain text: the formatting an announcement allows does not apply here.',
                maxLength: 160,
            ),
            new BrandingToken(
                name: 'banner.tone',
                type: TokenType::Option,
                group: 'Scheme and behaviour',
                default: 'notice',
                deepest: CascadeLevel::Version,
                purpose: 'Which state colour the banner takes.',
                options: ['notice', 'warning', 'danger'],
            ),
        ];
    }

    /**
     * Security: who may frame a project's pages.
     *
     * @return list<BrandingToken>
     */
    private static function security(): array
    {
        return [
            new BrandingToken(
                name: 'security.frame-ancestors',
                type: TokenType::OriginList,
                group: 'Security',
                default: "'self'",
                deepest: CascadeLevel::Project,
                /*
                 * 🛑 The purpose text states what the value does, and that
                 * sentence is load-bearing. It said "not yet enforced … protects
                 * nothing" for nine phases after `DocumentController` began
                 * carrying it on every served file (RM-142), which is the same
                 * failure in the other direction: an operator told a control is
                 * inert will not trust it, or will add a second one.
                 *
                 * The theme publish writes the resolved value to the project
                 * row, so the header needs no theme resolution per request
                 * (§9.2). `DocumentationPolicyTest` proves the chain, and
                 * `OperatorDocsAccuracyTest` holds this text to the enforcing code.
                 */
                purpose: '🛑 Per project, an explicit allowlist, never a wildcard. '
                    .'**Enforced** as the `frame-ancestors` directive of the documentation '
                    .'Content-Security-Policy, on every file the project serves, HTML or not. '
                    .'A published change takes effect with no rebuild: on a reader\'s next request, '
                    .'a revalidation included, and in a shared cache when its copy of a public page expires.',
            ),
        ];
    }
}
