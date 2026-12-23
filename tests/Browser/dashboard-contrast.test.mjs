// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
/*
 * 🛑 SPEC 9.5.1 (RM-74, Q-05): the dashboard meets WCAG 2.2 AA, colour
 * contrast included.
 *
 * `tests/Vue/dashboard-axe.test.js` runs axe over every Inertia page in jsdom,
 * with `color-contrast` turned OFF, because jsdom computes no styles and axe
 * can only answer `incomplete` there. Reporting an `incomplete` as a pass would
 * be a green run that checked nothing, so that rule needs a real browser.
 * This file is that browser: the machine's own Chrome, the dashboard as the
 * edge serves it, with the built stylesheet, signed in as an organisation
 * admin so the project settings pages render too.
 *
 * 🛑 A page passes only when axe finds no contrast violation AND checked at
 * least one element. Zero checked elements means the rule did not run on the
 * page (an error page, an empty render), which is no evidence either way.
 *
 * Environment: see tests/Browser/dashboard-pages.mjs.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { launch, pagesFor, seedFixture, signIn, skip, url } from './dashboard-pages.mjs'

const require = createRequire(import.meta.url)
const axeSource = readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8')

async function contrastOf(page, path) {
    const response = await page.goto(url(path))
    assert.equal(response.status(), 200, `${path} answered ${response.status()}`)
    await page.locator('h1, h2').first().waitFor()

    // 🛑 Evaluated over the DevTools protocol, not added as a <script>.
    // The dashboard's CSP refuses an inline script, as it should. Disabling
    // the CSP for the run (`bypassCSP`) would also let inline styles apply
    // that production blocks, and the contrast measured would be a different
    // page's.
    await page.evaluate(axeSource)

    return page.evaluate(async () => {
        const result = await window.axe.run(document, { runOnly: { type: 'rule', values: ['color-contrast'] } })
        const nodes = (list) => list.flatMap((rule) => rule.nodes)

        // WCAG 2.x relative luminance and contrast ratio, for what axe leaves
        // undecided.
        const channel = (c) => {
            const v = c / 255

            return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4
        }
        const rgba = (css) => {
            const probe = document.createElement('canvas').getContext('2d')
            probe.fillStyle = css
            probe.fillRect(0, 0, 1, 1)

            return [...probe.getImageData(0, 0, 1, 1).data]
        }
        const luminance = ([r, g, b]) => 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b)
        const ratio = (a, b) => {
            const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x)

            return (hi + 0.05) / (lo + 0.05)
        }

        /*
         * 🛑 An undecided element is decided here, never passed. axe gives up
         * on an element another overlaps (elmPartiallyObscuring) or one over a
         * background image, and that is where a failing grey hid in RM-74's
         * first run. It is measured against the nearest ancestor with an
         * opaque background, at WCAG's thresholds. Only a decorative glyph
         * (`aria-hidden`, which axe cannot measure, nonBmp) is excused: it is
         * not text a person reads.
         */
        const decide = (node) => {
            const element = document.querySelector(node.target[0])
            const reason = node.any.map((check) => check.data?.messageKey ?? check.message).join('; ')

            if (element === null) {
                return `${node.target.join(' ')}: undecided (${reason}) and not found to measure`
            }

            if (element.closest('[aria-hidden="true"]') !== null && reason === 'nonBmp') {
                return null
            }

            const style = getComputedStyle(element)
            let surface = element

            /*
             * 🛑 Every translucent layer between the text and the first
             * opaque one is kept and composited, and so is the text's own
             * alpha and any `opacity` it is faded with: measured as if
             * opaque, `text-foreground/60` or a faded panel passed a failing
             * element (RM-772, B69-8).
             */
            const layers = []

            while (surface !== null && rgba(getComputedStyle(surface).backgroundColor)[3] < 255) {
                const layer = rgba(getComputedStyle(surface).backgroundColor)

                if (layer[3] > 0) {
                    layers.push(layer)
                }

                surface = surface.parentElement
            }

            for (let above = surface; above !== null; above = above.parentElement) {
                if (Number(getComputedStyle(above).opacity) < 1) {
                    return `${node.target.join(' ')}: undecided (${reason}) and its background is faded with opacity, which cannot be measured`
                }
            }

            let opacity = 1

            for (let at = element; at !== surface && at !== null; at = at.parentElement) {
                opacity *= Number(getComputedStyle(at).opacity)
            }

            if (surface !== null && getComputedStyle(surface).backgroundImage !== 'none') {
                return `${node.target.join(' ')}: undecided (${reason}) and over an image, which cannot be measured`
            }

            // No ancestor paints: the text sits on the page's canvas, which
            // is CSS `Canvas` in the root's colour scheme.
            const canvas = () => {
                const probe = document.createElement('div')
                probe.style.backgroundColor = 'Canvas'
                document.documentElement.append(probe)
                const colour = getComputedStyle(probe).backgroundColor
                probe.remove()

                return colour
            }
            // One layer over an opaque one, by its alpha.
            const over = (top, under) => [0, 1, 2].map((i) => top[i] * (top[3] / 255) + under[i] * (1 - top[3] / 255)).concat(255)
            const background = layers.reduceRight(
                (under, layer) => over(layer, under),
                rgba(surface === null ? canvas() : getComputedStyle(surface).backgroundColor),
            )
            const text = rgba(style.color)
            const measured = ratio(over([text[0], text[1], text[2], text[3] * opacity], background), background)
            const size = parseFloat(style.fontSize)
            const large = size >= 24 || (size >= 18.66 && Number(style.fontWeight) >= 700)
            const needed = large ? 3 : 4.5

            return measured >= needed ? null : `${node.target.join(' ')}: measured ${measured.toFixed(2)}:1 by hand (${reason}), needs ${needed}:1`
        }

        const undecided = nodes(result.incomplete)

        return {
            checked: nodes(result.passes).length + nodes(result.violations).length + undecided.length,
            violations: [
                ...nodes(result.violations).map((node) => `${node.target.join(' ')}: ${node.failureSummary.replace(/\s+/g, ' ')}`),
                ...undecided.map(decide).filter((line) => line !== null),
            ],
            incomplete: undecided.map((node) => `${node.target.join(' ')}: ${node.any.map((check) => check.data?.messageKey ?? check.message).join('; ')}`),
        }
    })
}

/** What is wrong with one page's result, as lines; none when it passes. */
function problems(path, result) {
    if (result.checked === 0) {
        return [`${path}: axe checked no element for contrast, so the page proves nothing`]
    }

    return result.violations.map((line) => `${path}: ${line}`)
}

/*
 * Both colour schemes. The pages carry Tailwind `dark:` variants, which apply
 * under `prefers-color-scheme: dark`, so a person whose system is dark gets a
 * second set of colours, and §9.5.1 does not exempt it.
 */
for (const colorScheme of ['light', 'dark']) {
    test(`every dashboard page meets WCAG 2.2 AA colour contrast in a real browser (${colorScheme})`, { skip, timeout: 300_000 }, async () => {
        await sweep(colorScheme)
    })
}

async function sweep(colorScheme) {
    const person = seedFixture()
    const { guest, signedIn } = pagesFor(person)
    const browser = await launch()
    const report = []

    try {
        const page = await (await browser.newContext({ colorScheme })).newPage()

        for (const path of guest) {
            report.push([path.startsWith('/invitations/') ? '/invitations/{code}' : path, await contrastOf(page, path)])
        }

        await signIn(page, person)

        for (const path of signedIn) {
            report.push([path, await contrastOf(page, path)])
        }
    } finally {
        await browser.close()

        // What was checked, and what axe could not decide, in the job's log:
        // an `incomplete` is reported rather than passed or failed, so the
        // log is where a reader sees how much of each page it covers.
        for (const [path, result] of report) {
            console.log(`${colorScheme} ${path}: ${result.checked} checked, ${result.violations.length} violations, ${result.incomplete.length} undecided`)

            for (const line of result.incomplete) {
                console.log(`    undecided: ${line}`)
            }
        }
    }

    // Every page is swept before judging, so one run names every failure
    // rather than stopping at the first page with one.
    assert.deepEqual(
        report.flatMap(([path, result]) => problems(path, result)),
        [],
        `${colorScheme}: colour contrast below WCAG 2.2 AA (4.5:1 for text, 3:1 for large text)`,
    )
}
