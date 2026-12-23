// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
/*
 * 🛑 SPEC 8.15.5, 8.15.6 and 8.15.8: the runtime as a real page loads it, with the
 * tag DocUp injects, beside a page script and a search box of the page's own
 * (RM-475, RM-476, RM-477).
 *
 * jsdom has no `showPopover()`, so the way the dialog closes by itself, and the
 * `toggle` that gives the focus back, happen only here. The page and the two
 * endpoints are answered by the test, so no DocUp has to be running.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { launch, skip as unavailable } from './dashboard-pages.mjs'
import { payload, runtimeSource } from '../Js/harness.mjs'

const skip = process.env.DOCUP_BROWSER_EXECUTABLE ? false : unavailable
const PAGE = `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Guide</title>
<meta name="docup" content="b=0192f0a0-0000-7000-8000-000000000001">
<script>const el = 'the page'; let t = 1; function render() { return 'the page' }</script>
<script defer src="/_/addons/docup.js"></script></head>
<body><a id="before" href="/a">Before</a>
<form role="search"><input type="search" aria-label="Search this site"></form>
<a id="after" href="/b">After</a><h1>Guide</h1></body></html>`

const answer = {
    query: 'install',
    results: [{ title: 'Install', href: '/en/v1/install.html', excerpt: 'install' }],
}

async function reader(browser) {
    const page = await browser.newPage()
    const errors = []
    page.on('pageerror', (error) => errors.push(error.message))

    await page.route('**/*', (route) => {
        const { pathname } = new URL(route.request().url())
        const json = (body) => route.fulfill({ contentType: 'application/json', body: JSON.stringify(body) })

        if (pathname === '/_/addons/docup.js') return route.fulfill({ contentType: 'text/javascript', body: runtimeSource() })
        if (pathname === '/_/search') return json(answer)
        if (pathname === '/_/addons') {
            return json(payload({ search: { enabled: true, endpoint: '/_/search', takeover: true, selector: "input[type='search'], [role='search'] input" } }))
        }

        return route.fulfill({ contentType: 'text/html', body: PAGE })
    })
    await page.addInitScript(() => {
        const attach = Element.prototype.attachShadow
        Element.prototype.attachShadow = function (options) {
            const root = attach.call(this, options)
            window.docupRoot ??= root

            return root
        }
    })
    await page.goto('http://docs.example.test/en/v1/guide.html')
    await page.waitForSelector('[data-docup-takeover]')

    return { page, errors }
}

const isOpen = (page) => page.evaluate(() => window.docupRoot.querySelector('#docup-search').matches(':popover-open'))
const active = (page) => page.evaluate(() => document.activeElement.id || document.activeElement.type || document.activeElement.tagName)

test('the runtime shares no name with the page', { skip, timeout: 60_000 }, async () => {
    const browser = await launch()

    try {
        const { page, errors } = await reader(browser)
        await page.addScriptTag({ content: "window.seen = [typeof roots, typeof start, typeof TAG, CSS.escape('a b'), el, t, render()]" })

        assert.deepEqual(await page.evaluate(() => window.seen), ['undefined', 'undefined', 'undefined', 'a\\ b', 'the page', 1, 'the page'])
        assert.deepEqual(errors, [])
    } finally {
        await browser.close()
    }
})

test('the search closes, gives the focus back, and lets it go', { skip, timeout: 60_000 }, async () => {
    const browser = await launch()

    try {
        const { page } = await reader(browser)

        await page.focus('#before')
        await page.keyboard.press('Tab')
        assert.equal(await active(page), 'search')
        assert.equal(await isOpen(page), false, '3.2.1: the focus opens nothing')
        await page.keyboard.press('Tab')
        assert.equal(await active(page), 'after', '2.1.2: Tab goes past the box')

        for (const close of [() => page.keyboard.press('Escape'), () => page.mouse.click(5, 700)]) {
            await page.click('[type=search]')
            assert.equal(await isOpen(page), true)
            await close()
            await page.waitForTimeout(200) // The browser sends `toggle` just after it has closed.
            assert.equal(await isOpen(page), false, 'and it stays closed')
        }

        await page.focus('[type=search]')
        await page.keyboard.type('install')
        assert.equal(await page.evaluate(() => window.docupRoot.querySelector('[data-docup-search]').value), 'install', 'no letter is lost on the way')
    } finally {
        await browser.close()
    }
})

test('a result opens with a click', { skip, timeout: 60_000 }, async () => {
    const browser = await launch()

    try {
        const { page } = await reader(browser)
        await page.click('[type=search]')
        await page.keyboard.type('install')
        const result = await page.waitForFunction(() => window.docupRoot.querySelector('#docup-results [role=option]'))
        const { x, y, width, height } = await result.evaluate((node) => node.getBoundingClientRect().toJSON())

        await page.mouse.click(x + width / 2, y + height / 2)
        await page.waitForURL('**/en/v1/install.html')
    } finally {
        await browser.close()
    }
})
