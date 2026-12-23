// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
/*
 * 🛑 SPEC 9.5.1 (RM-74): the controls DocUp adds to a reader's page, its
 * version menu and its search, meet WCAG 2.2 AA in a real browser.
 *
 * `tests/Js` drives the same code in jsdom, which lays nothing out. It can say
 * which element has the focus and not whether anyone can see it. This opens a
 * published page as the edge serves it, in both colour schemes, with each
 * control closed and open.
 *
 * Environment: see tests/Browser/dashboard-pages.mjs.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { base, launch, seedFixture, skip } from './dashboard-pages.mjs'

const axeSource = readFileSync(createRequire(import.meta.url).resolve('axe-core/axe.min.js'), 'utf8')
const RULES = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']

async function violations(page, state) {
    await page.evaluate(axeSource)

    return page.evaluate(async ([rules, where]) => {
        const result = await window.axe.run(document, { runOnly: { type: 'tag', values: rules } })
        const lines = (list) => list.flatMap((rule) => rule.nodes.map((node) => `${where}: ${rule.id} ${node.target.flat().join(' ')} ${node.any.map((check) => check.message).join('; ')}`))

        // What axe cannot decide is reported too: nobody else would look. The
        // exception is the version button's `aria-controls`, which axe never
        // decides beside `aria-haspopup`; the test looks that one up itself.
        const undecided = result.incomplete.filter((rule) => !(rule.id === 'aria-valid-attr-value'
            && rule.nodes.every((node) => node.target.flat().at(-1) === 'button[aria-haspopup="listbox"]')))

        return [...lines(result.violations), ...lines(undecided)]
    }, [RULES, state])
}

/** The element with the focus, through the shadow root, and how it shows it. */
const focused = () => {
    const host = document.activeElement
    const element = (host?.matches('docup-chrome') ? window.docupRoot.activeElement : host) ?? document.body
    const style = getComputedStyle(element)
    const box = element.getBoundingClientRect()

    return {
        name: `${element.tagName.toLowerCase()} ${(element.getAttribute('aria-label') ?? element.textContent.trim()).slice(0, 30)}`,
        ring: (style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0) || style.boxShadow !== 'none',
        small: element.matches('button, input, a') && (box.width < 24 || box.height < 24),
        isBody: element === document.body,
    }
}

/** The first visible element in the chrome that matches, by selector and text. */
async function inChrome(page, selector, text = '') {
    const handle = await page.waitForFunction(([css, words]) => [...window.docupRoot?.querySelectorAll(css) ?? []]
        .find((element) => element.getClientRects().length > 0 && element.textContent.includes(words)), [selector, text])

    return handle.asElement()
}

for (const colorScheme of ['light', 'dark']) {
    test(`the reader's controls meet WCAG 2.2 AA in a real browser (${colorScheme})`, { skip, timeout: 180_000 }, async () => {
        const person = seedFixture()
        const browser = await launch()
        const problems = []

        try {
            const page = await (await browser.newContext({ colorScheme, viewport: { width: 1280, height: 800 } })).newPage()
            // The seam tests/Js/harness.mjs uses: the root stays closed, as the
            // runtime insists, and the test keeps the reference it returned.
            await page.addInitScript(() => {
                const attach = Element.prototype.attachShadow
                Element.prototype.attachShadow = function (options) {
                    const root = attach.call(this, options)

                    if (this.matches('docup-chrome')) {
                        window.docupRoot = root
                    }

                    return root
                }
            })

            const response = await page.goto(`http://${person.reader}:${new URL(base).port || 80}/en/latest/`)
            assert.equal(response.status(), 200)
            const menu = await inChrome(page, '[data-docup-switcher]')
            const search = await inChrome(page, 'button[aria-haspopup="dialog"]')

            // axe walks `host.shadowRoot`, which is null for a closed root. Set
            // only now, after the runtime has checked that it is.
            await page.evaluate(() => Object.defineProperty(document.querySelector('docup-chrome'), 'shadowRoot', { value: window.docupRoot }))

            assert.equal(await menu.evaluate((button) => window.docupRoot.querySelector(`#${button.getAttribute('aria-controls')}`)?.getAttribute('role')), 'listbox')
            problems.push(...await violations(page, 'closed'))

            /*
             * 🛑 The walk must reach both controls: if Tab never entered the
             * chrome, the loop below recorded nothing and passed (RM-772,
             * B69-9).
             */
            const reached = { menu: false, search: false }

            for (let press = 0; press < 12; press++) {
                await page.keyboard.press('Tab')
                const at = await page.evaluate(focused)
                const [onMenu, onSearch] = await page.evaluate(([one, two]) => [window.docupRoot.activeElement === one, window.docupRoot.activeElement === two], [menu, search])
                reached.menu ||= onMenu
                reached.search ||= onSearch

                if (!at.isBody && !at.ring) {
                    problems.push(`2.4.7: focus cannot be seen on ${at.name}`)
                }

                if (at.small) {
                    problems.push(`2.5.8: ${at.name} is under 24px`)
                }
            }

            assert.deepEqual(reached, { menu: true, search: true }, 'Tab reached the version menu and the search')

            await menu.focus()
            await page.keyboard.press('Enter')
            await inChrome(page, '#docup-versions [role=option]', 'v1')
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 1280, 'the version menu fits a wide page')
            problems.push(...await violations(page, 'version menu open'))
            await page.keyboard.press('Escape')
            assert.equal(await menu.getAttribute('aria-expanded'), 'false', 'Escape closes the version menu')

            await search.focus()
            await page.keyboard.press('Enter')
            await (await inChrome(page, '[role=combobox]')).fill('install')
            await inChrome(page, '#docup-results [role=option]', 'Install')
            problems.push(...await violations(page, 'search open with results'))
            await page.setViewportSize({ width: 320, height: 640 })
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 320, '1.4.10: search at 320px')
            await page.keyboard.press('Escape')
            assert.equal(await page.evaluate(() => window.docupRoot.querySelector('[role=combobox]').getClientRects().length), 0, 'Escape closes the search')
            // The runtime gives the focus back on the popover's `toggle` event,
            // which the browser sends just after it has closed.
            await page.waitForFunction((button) => window.docupRoot.activeElement === button, search, { timeout: 5_000 })
            await menu.click()
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 320, '1.4.10: the version menu at 320px')

            const { left, right } = await (await inChrome(page, '#docup-versions')).evaluate((list) => list.getBoundingClientRect())
            assert.ok(left >= 0 && right <= 320, `1.4.10: the version menu runs from ${left} to ${right} on a 320px page`)
        } finally {
            await browser.close()
        }

        assert.deepEqual([...new Set(problems)], [], 'below WCAG 2.2 AA')
    })
}
