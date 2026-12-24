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
import { measureContrast, problems } from './contrast.mjs'
import { componentOf, launch, pagesFor, seedFixture, signIn, skip, unswept, url } from './dashboard-pages.mjs'

/** The Inertia components the sweep has rendered, for RM-750's coverage check. */
const seen = new Set()

async function contrastOf(page, path) {
    const response = await page.goto(url(path))
    assert.equal(response.status(), 200, `${path} answered ${response.status()}`)
    await page.locator('h1, h2').first().waitFor()
    seen.add(await componentOf(page))

    return measureContrast(page)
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

    // RM-750: every page component was rendered here, or is named in NOT_SWEPT with why.
    assert.deepEqual(unswept(seen), [], 'a page under resources/js/Pages is neither swept nor named in NOT_SWEPT')

    // Every page is swept before judging, so one run names every failure
    // rather than stopping at the first page with one.
    assert.deepEqual(
        report.flatMap(([path, result]) => problems(path, result)),
        [],
        `${colorScheme}: colour contrast below WCAG 2.2 AA (4.5:1 for text, 3:1 for large text)`,
    )
}
