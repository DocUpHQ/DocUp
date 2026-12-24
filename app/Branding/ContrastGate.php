<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Branding;

use App\Branding\Values\ColourValue;
use App\Branding\Values\TokenValue;

/**
 * 🛑 §8.14.5's contrast gate.
 *
 * > "WCAG 2.2 contrast MUST be computed over a fixed foreground/background
 * > matrix in both colour schemes at publish: warn below 4.5:1, **refuse
 * > publication below 3:1**, operator override audited. 🛑 The documentation
 * > MUST state honestly that this gate is a safety net and still permits
 * > shipping AA-failing themes."
 *
 * ## The one formula, and where it comes from
 *
 * WCAG 2.x defines relative luminance as a weighted sum of linearised sRGB
 * channels, and contrast as `(L_lighter + 0.05) / (L_darker + 0.05)`. Both are
 * reproduced here exactly, including the 0.04045 / 12.92 piecewise transfer
 * function. WCAG 2.2 and the published sRGB standard both use 0.04045. The
 * 0.03928 a reader may meet elsewhere came from an early sRGB draft, and was
 * in WCAG 2.0 and 2.1 until WCAG corrected it in 2021.
 *
 * ## 🛑 Translucency
 *
 * A colour with alpha has no contrast ratio of its own. The gate composites it
 * over the pair's background, and composites the background over what the
 * chrome paints it on: the page surface over
 * {@see ColourScheme::fallbackBackdrop()}, the browser's own canvas, and every
 * other surface over that page.
 *
 * 🛑 Over the theme's own page, not over white or black alone. A 5% white
 * code tint on a dark page was judged as if painted on white, and passed at
 * 18.88:1 a pair that reads at 1.24:1 (RM-799, B29-8).
 *
 * ## What this class deliberately does not do
 *
 * It does not decide whether publication proceeds. {@see ContrastReport} says
 * what it found; {@see ThemeRevisions} decides, because the decision needs the
 * override and the audit event and this needs neither.
 */
final class ContrastGate
{
    /** The surface every other surface is painted on. */
    private const string PAGE = 'color.surface.page';

    /**
     * Judge one resolved token set, in both schemes.
     *
     * @param  array<string, TokenValue>  $light  resolved light-scheme values
     * @param  array<string, TokenValue>  $dark  resolved dark-scheme values
     */
    public static function judge(array $light, array $dark): ContrastReport
    {
        $findings = [];

        foreach (ColourScheme::both() as $scheme) {
            $values = $scheme === ColourScheme::Light ? $light : $dark;
            $pageColour = $values[self::PAGE] ?? null;
            $page = $pageColour instanceof ColourValue
                ? $pageColour->over($scheme->fallbackBackdrop())
                : $scheme->fallbackBackdrop();

            foreach (ContrastMatrix::pairs() as $pair) {
                $foreground = $values[$pair['foreground']] ?? null;
                $background = $values[$pair['background']] ?? null;

                /*
                 * 🛑 A missing or non-colour token is skipped rather than
                 * assumed. The resolver always supplies every registry token,
                 * so this can only happen if the matrix names a token the
                 * registry dropped — and
                 * `ContrastGateTest::test_the_matrix_names_only_colour_tokens_the_registry_defines()`
                 * asserts that it does not. Silently defaulting to black-on-white here would
                 * make that test unnecessary and the gate wrong.
                 */
                if (! $foreground instanceof ColourValue || ! $background instanceof ColourValue) {
                    continue;
                }

                $backdrop = $pair['background'] === self::PAGE
                    ? $page
                    : $background->over($page);
                $ratio = self::ratio($foreground->over($backdrop), $backdrop);

                $findings[] = new ContrastFinding(
                    foreground: $pair['foreground'],
                    background: $pair['background'],
                    scheme: $scheme,
                    role: $pair['role'],
                    surface: $pair['surface'],
                    ratio: $ratio,
                    verdict: self::verdict($ratio, $pair['role']),
                );
            }
        }

        return new ContrastReport($findings);
    }

    /**
     * WCAG 2.2's contrast ratio between two opaque sRGB colours.
     *
     * @param  array{float, float, float}  $a  each channel 0-1, gamma-encoded
     * @param  array{float, float, float}  $b
     */
    public static function ratio(array $a, array $b): float
    {
        $first = self::relativeLuminance($a);
        $second = self::relativeLuminance($b);

        $lighter = max($first, $second);
        $darker = min($first, $second);

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    /**
     * WCAG 2.2's relative luminance.
     *
     * @param  array{float, float, float}  $srgb  each channel 0-1, gamma-encoded
     */
    public static function relativeLuminance(array $srgb): float
    {
        return 0.2126 * self::linearise($srgb[0])
            + 0.7152 * self::linearise($srgb[1])
            + 0.0722 * self::linearise($srgb[2]);
    }

    /**
     * 🛑 §8.14.5's two thresholds, applied with {@see ContrastRole}'s reading.
     *
     * The comparison is `<` and not `<=`, so a pair at exactly 3.00:1 passes
     * the refusal and a pair at exactly 4.50:1 passes the warning. That is
     * WCAG's own reading of "at least", and it matters: a theme computed to
     * land exactly on the line is a theme somebody designed to the standard.
     */
    private static function verdict(float $ratio, ContrastRole $role): ContrastVerdict
    {
        if ($ratio < $role->refuseBelow()) {
            return ContrastVerdict::Refuse;
        }

        return $ratio < $role->warnBelow() ? ContrastVerdict::Warn : ContrastVerdict::Pass;
    }

    /**
     * 🛑 The piecewise sRGB transfer function, with its 0.04045 breakpoint.
     *
     * 0.04045 and 12.92 are the figures in WCAG 2.2's definition of relative
     * luminance and in the published sRGB standard. 0.03928 is the older
     * figure, from an early sRGB draft, which WCAG 2.0 and 2.1 carried until
     * 2021. The two differ in the fourth decimal place over a range where
     * nothing rounds differently, so this is not a reason to change it.
     */
    private static function linearise(float $channel): float
    {
        $channel = max(0.0, min(1.0, $channel));

        return $channel <= 0.04045
            ? $channel / 12.92
            : (($channel + 0.055) / 1.055) ** 2.4;
    }
}
