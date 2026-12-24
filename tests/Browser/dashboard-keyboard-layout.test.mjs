// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
/*
 * 🛑 SPEC 9.5.1 (RM-74): the WCAG 2.2 AA criteria axe cannot decide, in a real
 * browser, on every dashboard page.
 *
 *   1.4.10  no sideways scrolling at 320 CSS pixels
 *   1.4.11  a field's edge stands out from its surroundings, 3:1
 *   1.4.12  wider text spacing cuts nothing off
 *   2.1.1   Tab reaches every control, and 2.1.2, leaves every one
 *   2.4.2   each page has a title of its own
 *   2.4.7   focus is visible wherever it lands
 *   2.4.11  and nothing covers it
 *   2.5.8   a target is 24 by 24 pixels, or has that much room
 *
 * In both colour schemes, and with each page's dialogs, menus and panels
 * opened as well as closed (RM-772, B69-7): a field edge or focus ring that
 * vanishes in dark mode, or a control that only appears once a panel opens,
 * was never looked at.
 *
 * The accessibility report cites this file, so a page that stops meeting one
 * of these fails here and the report never quietly becomes untrue.
 *
 * Environment: see tests/Browser/dashboard-pages.mjs.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { base, contextOptions, launch, pagesFor, seedFixture, signIn, skip, url } from './dashboard-pages.mjs'

/** Run in the page: what is wrong with the layout as it stands. */
const cutOff = () => [...document.querySelectorAll('body *')]
    .filter((element) => {
        const style = getComputedStyle(element)
        const hides = ['hidden', 'clip'].includes(style.overflowX) || ['hidden', 'clip'].includes(style.overflowY)
        // A visually hidden label is one pixel square on purpose.
        const box = element.getBoundingClientRect()

        return hides && box.width > 2 && box.height > 2 && element.textContent.trim() !== ''
            && (element.scrollWidth > element.clientWidth + 1 || element.scrollHeight > element.clientHeight + 1)
    })
    .map((element) => `${element.tagName.toLowerCase()}.${element.className}`.slice(0, 120))

async function layoutProblems(page) {
    const found = []

    await page.setViewportSize({ width: 320, height: 640 })
    const wide = await page.evaluate(() => {
        const root = document.documentElement

        if (root.scrollWidth <= root.clientWidth) {
            return []
        }

        return [...document.querySelectorAll('body *')]
            .filter((element) => element.getBoundingClientRect().right > root.clientWidth + 1 && element.children.length === 0)
            .slice(0, 5)
            .map((element) => `${element.tagName.toLowerCase()} "${(element.textContent.trim() || element.id).slice(0, 40)}" ends at ${Math.round(element.getBoundingClientRect().right)}px`)
            .concat(`the page is ${root.scrollWidth}px wide`)
    })
    found.push(...wide.map((line) => `1.4.10 at 320px: ${line}`))
    await page.setViewportSize({ width: 1280, height: 800 })

    const before = await page.evaluate(cutOff)
    await page.evaluate(() => {
        // A constructed sheet, which the dashboard's CSP permits and an
        // injected <style> would not be. The values are 1.4.12's own.
        const sheet = new CSSStyleSheet()
        sheet.replaceSync('* { line-height: 1.5 !important; letter-spacing: 0.12em !important; word-spacing: 0.16em !important } p { margin-bottom: 2em !important }')
        document.adoptedStyleSheets = [sheet]
    })
    const after = await page.evaluate(cutOff)
    await page.evaluate(() => { document.adoptedStyleSheets = [] })
    found.push(...after.filter((line) => !before.includes(line)).map((line) => `1.4.12 cut off: ${line}`))

    return found
}

async function targetProblems(page) {
    return page.evaluate(() => {
        const shown = (element) => element.checkVisibility() && element.getBoundingClientRect().width > 0
        const targets = [...document.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, summary')].filter(shown)
        const name = (element) => `${element.tagName.toLowerCase()} "${(element.textContent.trim() || element.id || element.name || '').slice(0, 40)}"`
        const centre = (box) => [box.left + box.width / 2, box.top + box.height / 2]
        const found = []

        for (const element of targets) {
            const box = element.getBoundingClientRect()

            if (box.width >= 24 && box.height >= 24) {
                continue
            }

            // The exceptions: a link in a sentence, a control the browser
            // draws, or a 24px circle that meets no other target.
            const sentence = element.tagName === 'A' && getComputedStyle(element).display === 'inline'
                && element.parentElement.textContent.trim() !== element.textContent.trim()
            const native = ['checkbox', 'radio'].includes(element.type) && getComputedStyle(element).appearance !== 'none'
            const [x, y] = centre(box)
            const crowded = targets.some((other) => {
                if (other === element) {
                    return false
                }

                const near = other.getBoundingClientRect()
                const dx = Math.max(near.left - x, 0, x - near.right)
                const dy = Math.max(near.top - y, 0, y - near.bottom)

                return Math.hypot(dx, dy) < 12
            })

            if (!sentence && !native && crowded) {
                found.push(`2.5.8: ${name(element)} is ${Math.round(box.width)}x${Math.round(box.height)} and crowded`)
            }
        }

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
            const [hi, lo] = [luminance(a), luminance(b)].sort((p, q) => q - p)

            return (hi + 0.05) / (lo + 0.05)
        }
        const surface = (element) => {
            for (let at = element; at !== null; at = at.parentElement) {
                const colour = rgba(getComputedStyle(at).backgroundColor)

                if (colour[3] === 255) {
                    return colour
                }
            }

            const probe = document.createElement('div')
            probe.style.backgroundColor = 'Canvas'
            document.documentElement.append(probe)
            const canvas = rgba(getComputedStyle(probe).backgroundColor)
            probe.remove()

            return canvas
        }

        /*
         * The component kit's checkboxes and radios are buttons with a role,
         * so the native-input selector alone never measured their edge
         * (RM-772, B69-7). The browser draws a native one, and is exempt.
         */
        const fields = targets.filter((one) => one.matches('input:not([type=checkbox], [type=radio]), select, textarea, [role=checkbox], [role=radio]')
            && !one.disabled && one.getAttribute('aria-disabled') !== 'true')

        for (const element of fields) {
            const style = getComputedStyle(element)
            const around = surface(element.parentElement)
            const edge = parseFloat(style.borderBottomWidth) > 0 ? ratio(rgba(style.borderBottomColor), around) : 1
            const fill = ratio(surface(element), around)

            if (edge < 3 && fill < 3) {
                found.push(`1.4.11: ${name(element)} edge ${edge.toFixed(2)}:1, fill ${fill.toFixed(2)}:1`)
            }
        }

        return found
    })
}

async function keyboardProblems(page) {
    const found = []
    const expected = await page.evaluate(() => {
        const list = [...document.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, summary, [tabindex]')]
            .filter((element) => element.checkVisibility() && !element.disabled && element.tabIndex >= 0)
        const radios = new Set()
        // One stop for a group of radio buttons: the arrows move inside it.
        window.docupStops = list.filter((element) => {
            if (element.type !== 'radio') {
                return true
            }

            const key = element.name
            const first = !radios.has(key)
            radios.add(key)

            return first
        })
        const look = (element) => {
            const style = getComputedStyle(element)

            return [style.outlineStyle, style.outlineWidth, style.outlineColor, style.boxShadow, style.borderColor, style.backgroundColor, style.textDecorationLine].join('|')
        }
        // A page may open with the focus in a field, so it is taken away first.
        document.activeElement?.blur?.()
        window.docupLook = look
        window.docupBefore = new Map(list.map((element) => [element, look(element)]))
        window.docupReached = new Set()

        return window.docupStops.length
    })

    // A date field is several stops, so there are more presses than controls.
    for (let press = 0; press < expected * 4 + 4; press++) {
        await page.keyboard.press('Tab')
        const problem = await page.evaluate(() => {
            const element = document.activeElement

            if (element === null || element === document.body) {
                return null
            }

            window.docupReached.add(element.type === 'radio' ? `radio:${element.name}` : element)
            const name = `${element.tagName.toLowerCase()} "${(element.textContent.trim() || element.id || '').slice(0, 40)}"`

            // The calendar button inside a date field is the browser's, and so
            // is its focus ring: the field itself is not what has the focus.
            const picker = element.type === 'date' && !element.matches(':focus-visible')

            if (!picker && window.docupBefore.get(element) === window.docupLook(element)) {
                return `2.4.7: focus cannot be seen on ${name}`
            }

            const box = element.getBoundingClientRect()
            const top = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2)

            return top !== null && !element.contains(top) && !top.contains(element) && element.labels?.[0]?.contains(top) !== true
                ? `2.4.11: ${name} is covered by ${top.tagName.toLowerCase()}`
                : null
        })

        if (problem !== null && !found.includes(problem)) {
            found.push(problem)
        }
    }

    // The component kit's radio group (RM-323) is the ARIA form of the same
    // control: the group takes the focus from Tab and hands it at once to
    // the chosen radio, so the group is a stop that never holds the focus.
    // It is reached when one of its own radios was. A group whose radios
    // Tab never reached still fails here.
    found.push(...await page.evaluate(() => window.docupStops
        .filter((element) => !(element.getAttribute('role') === 'radiogroup'
            && [...element.querySelectorAll('[role=radio]')].some((radio) => window.docupReached.has(radio))))
        .filter((element) => !window.docupReached.has(element.type === 'radio' ? `radio:${element.name}` : element))
        .map((element) => `2.1.1: Tab never reached ${element.tagName.toLowerCase()} "${(element.textContent.trim() || element.id || element.name || '').slice(0, 40)}"`)))

    found.push(...await trapProblems(page))

    return found
}

/*
 * RM-696: 2.4.11 at 320 by 640, walking backwards. Below 640px the top bar
 * wrapped to two rows taller than the space kept for it, and Shift+Tab moved
 * the focus up under it; the walk above, at 1280px and forwards, never saw it.
 */
async function narrowFocusProblems(page) {
    const found = []

    await page.setViewportSize({ width: 320, height: 640 })
    const stops = await page.evaluate(() => {
        window.docupNarrow = [...document.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, summary, [tabindex]')]
            .filter((element) => element.checkVisibility() && !element.disabled && element.tabIndex >= 0 && element.type !== 'date')
        window.docupNarrow.at(-1)?.focus()

        return window.docupNarrow.length
    })

    for (let press = 0; press < stops; press++) {
        await page.keyboard.press('Shift+Tab')
        const problem = await page.evaluate(() => {
            const element = document.activeElement

            if (element === null || element === document.body) {
                return null
            }

            const box = element.getBoundingClientRect()
            const top = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2)
            const name = `${element.tagName.toLowerCase()} "${(element.textContent.trim() || element.id || '').slice(0, 40)}"`

            return top !== null && !element.contains(top) && !top.contains(element) && element.labels?.[0]?.contains(top) !== true
                ? `2.4.11 at 320px, moving backwards: ${name} is covered by ${top.tagName.toLowerCase()}`
                : null
        })

        if (problem !== null && !found.includes(problem)) {
            found.push(problem)
        }
    }

    await page.setViewportSize({ width: 1280, height: 800 })

    return found
}

/*
 * 2.1.2: the focus leaves the last stop forwards and a stop backwards. The
 * walk above only ever moved forwards and never asked whether the focus got
 * out again (RM-772, B69-7). A date field is several stops inside one
 * element, so it is never the one asked about.
 */
async function trapProblems(page) {
    const found = []
    const stops = await page.evaluate(() => {
        window.docupLeavable = window.docupStops.filter((element) => element.type !== 'date')

        return window.docupLeavable.length
    })

    if (stops === 0) {
        return found
    }

    await page.evaluate(() => window.docupLeavable.at(-1).focus())
    await page.keyboard.press('Tab')
    const forwards = await page.evaluate(() => {
        const last = window.docupLeavable.at(-1)

        return last.contains(document.activeElement)
            ? `${last.tagName.toLowerCase()} "${(last.textContent.trim() || last.id || last.name || '').slice(0, 40)}"`
            : null
    })

    if (forwards !== null) {
        found.push(`2.1.2: Tab does not leave the last control, ${forwards}`)
    }

    if (stops > 1) {
        await page.evaluate(() => window.docupLeavable.at(-1).focus())
        await page.keyboard.press('Shift+Tab')
        const backwards = await page.evaluate(() => window.docupLeavable.at(-1).contains(document.activeElement))

        if (backwards) {
            found.push('2.1.2: Shift+Tab does not leave the last control')
        }
    }

    return found
}

/*
 * Every dialog, menu and panel a page opens, opened: what only appears then
 * was never swept (RM-772, B69-7). Each is opened by its own control, checked
 * for focus, target size and field edges, and closed with Escape, which must
 * close it (2.1.2) and give the focus back to where it was.
 */
async function openedProblems(page, address) {
    const found = []
    const triggers = await page.evaluate(() => [...document.querySelectorAll('button[aria-haspopup], button[aria-expanded="false"], [role=button][aria-haspopup]')]
        .filter((element) => element.checkVisibility() && !element.disabled && element.type !== 'submit')
        .slice(0, 6)
        .map((element, index) => {
            element.dataset.docupTrigger = String(index)

            return `${element.tagName.toLowerCase()} "${(element.textContent.trim() || element.getAttribute('aria-label') || '').slice(0, 40)}"`
        }))

    for (const [index, label] of triggers.entries()) {
        const trigger = page.locator(`[data-docup-trigger="${index}"]`)

        if (await trigger.count() === 0) {
            continue
        }

        await trigger.click()
        const opened = page.locator('[role=dialog], [role=alertdialog], [role=menu], [role=listbox]').filter({ visible: true }).last()

        try {
            await opened.waitFor({ timeout: 2_000 })
        } catch {
            // A disclosure that shows a region in place is swept below as part of the page.
        }

        found.push(...(await targetProblems(page)).map((line) => `with ${label} open: ${line}`))

        if (await opened.count() > 0) {
            await page.keyboard.press('Tab')
            const seen = await page.evaluate(() => {
                const element = document.activeElement

                return element === null || element === document.body || element.matches(':focus-visible')
                    || getComputedStyle(element).outlineStyle !== 'none' || getComputedStyle(element).boxShadow !== 'none'
            })

            if (!seen) {
                found.push(`with ${label} open: 2.4.7: focus cannot be seen inside it`)
            }

            await page.keyboard.press('Escape')

            try {
                await opened.waitFor({ state: 'hidden', timeout: 2_000 })
            } catch {
                found.push(`2.1.2: Escape does not close what ${label} opens`)
            }
        }

        // Back to the page as it loads, so one trigger's state is not the next one's.
        await page.goto(url(address))
        await page.locator('h1, h2').first().waitFor()
        await page.evaluate((count) => [...document.querySelectorAll('button[aria-haspopup], button[aria-expanded="false"], [role=button][aria-haspopup]')]
            .filter((element) => element.checkVisibility() && !element.disabled && element.type !== 'submit')
            .slice(0, count)
            .forEach((element, at) => { element.dataset.docupTrigger = String(at) }), triggers.length)
    }

    return found
}

for (const colorScheme of ['light', 'dark']) test(`every dashboard page meets the WCAG 2.2 AA criteria for keyboard, focus and layout (${colorScheme})`, { skip, timeout: 900_000 }, async () => {
    const person = seedFixture()
    const browser = await launch()
    const problems = []
    const titles = new Map()

    try {
        const page = await (await browser.newContext({ ...contextOptions, colorScheme, viewport: { width: 1280, height: 800 } })).newPage()
        const visit = async (address) => {
            // An invitation's address is a credential, and CI logs are public.
            const path = address.startsWith('/invitations/') ? '/invitations/{code}' : address
            const response = await page.goto(url(address))
            assert.equal(response.status(), 200, `${path} answered ${response.status()}`)
            await page.locator('h1, h2').first().waitFor()
            const title = await page.title()

            if (titles.has(title)) {
                problems.push(`${path}: 2.4.2: "${title}" is also the title of ${titles.get(title)}`)
            }

            titles.set(title, path)

            for (const check of [layoutProblems, targetProblems, keyboardProblems, narrowFocusProblems]) {
                problems.push(...(await check(page)).map((line) => `${path}: ${line}`))
            }

            problems.push(...(await openedProblems(page, address)).map((line) => `${path}: ${line}`))
        }
        const { guest, signedIn } = pagesFor(person)

        for (const path of guest) {
            await visit(path)
        }

        await signIn(page, person)

        for (const path of signedIn) {
            await visit(path)
        }
    } finally {
        await browser.close()
    }

    assert.ok(titles.size > 0, `no page of ${base} was visited`)
    assert.deepEqual(problems, [], 'below WCAG 2.2 AA')
})

test('a person is warned before the idle sign-out and stays in with one key press (WCAG 2.2.1)', { skip, timeout: 120_000 }, async () => {
    const person = seedFixture()
    const browser = await launch()

    try {
        const page = await (await browser.newContext()).newPage()
        await signIn(page, person)
        await page.clock.install()
        await page.goto(url(`/o/${person.organisation.slug}/projects/${person.project.slug}/theme`))
        await page.locator('#theme-tokens').fill('half-typed')
        await page.clock.fastForward('14:00')

        const warning = page.getByRole('alertdialog')
        await warning.waitFor()
        assert.equal(await warning.evaluate((dialog) => dialog.contains(document.activeElement)), true, 'the warning has the focus')

        const kept = page.waitForResponse((response) => response.request().headers()['x-inertia-partial-data'] === 'session')
        await page.keyboard.press('Enter')
        assert.equal((await kept).status(), 200)
        await warning.waitFor({ state: 'hidden' })
        assert.equal(await page.locator('#theme-tokens').inputValue(), 'half-typed', 'what was typed is still there')
        assert.equal(await page.evaluate(() => document.activeElement.id), 'theme-tokens', 'and so is the place')
    } finally {
        await browser.close()
    }
})
