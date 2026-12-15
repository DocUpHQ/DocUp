// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
/*
 * Phase 42's first exit criterion (RM-21, D1-09; RM-24, O-03): a real browser
 * signs in through the RENDERED login page and lands on a page that answers
 * 200, with no redirect cycle.
 *
 * `tests/Feature/Auth/SignInJourneyTest.php` follows the redirects over HTTP.
 * What it cannot see is the page: that the Vue form really posts, and that the
 * installation branding is rendered rather than merely present in the props.
 * The review found exactly that gap: the §8.14.12 test passed for a page whose
 * form could not be submitted.
 *
 * It needs a running stack:
 *
 *   DOCUP_BROWSER_BASE  the dashboard origin, e.g. http://docup.localhost:8080.
 *                       Chrome resolves every `.localhost` name to loopback.
 *   DOCUP_BROWSER_SEED  a command printing tests/Browser/seed-sign-in.php's JSON.
 *
 * 🛑 Without them the tests SKIP, and with DOCUP_E2E=1 they FAIL instead, so
 * CI cannot pass by running nothing.
 *
 * The browser is the machine's own Google Chrome (`channel: 'chrome'`, in a
 * fresh temporary profile), so nothing is downloaded for it. CI's Ubuntu
 * runners ship Chrome. DOCUP_BROWSER_EXECUTABLE overrides it.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { execSync } from 'node:child_process'
import { chromium } from 'playwright-core'

const base = process.env.DOCUP_BROWSER_BASE
const seed = process.env.DOCUP_BROWSER_SEED
const required = process.env.DOCUP_E2E === '1'
const skip = !required && (!base || !seed) ? 'DOCUP_BROWSER_BASE and DOCUP_BROWSER_SEED are not set' : false

function fixture() {
    assert.ok(base && seed, 'DOCUP_E2E=1 needs DOCUP_BROWSER_BASE and DOCUP_BROWSER_SEED')

    const lines = execSync(seed, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] }).trim().split('\n')

    return JSON.parse(lines[lines.length - 1])
}

async function withPage(run) {
    const executablePath = process.env.DOCUP_BROWSER_EXECUTABLE
    const browser = await chromium.launch(executablePath ? { executablePath } : { channel: 'chrome' })

    try {
        const page = await (await browser.newContext()).newPage()

        // Every redirect on the person's way through: document loads and
        // Inertia's own requests, so a cycle is visible however it is
        // reached. Not the browser's own fetches (the favicon on every load),
        // which would repeat without anyone going round in a circle.
        const redirects = []
        page.on('response', (response) => {
            const kind = response.request().resourceType()

            if (['document', 'xhr', 'fetch'].includes(kind) && response.status() >= 300 && response.status() < 400) {
                redirects.push(`${response.status()} ${response.url()} -> ${response.headers().location}`)
            }
        })

        await run(page, redirects)
    } finally {
        await browser.close()
    }
}

const url = (path) => new URL(path, base).href

const normalise = (text) => text.replace(/\s+/g, ' ').trim()

/*
 * 🛑 RM-58 (D2-05), and Phase 42's last exit criterion: every active unsafe
 * mode shows its banner on every dashboard page. The banners the server
 * shared are read from the page's own data, so the check is "what the server
 * says is on, the person can see", whatever mode the stack runs. CI turns one
 * mode on for this job (DOCUP_EXPECT_UNSAFE_BANNER=1), so the check cannot
 * pass by there being nothing to show.
 */
async function assertBanners(page, where) {
    await page.locator('h1').first().waitFor()

    const { shared, shown } = await page.evaluate(() => {
        const data = JSON.parse(document.querySelector('script[data-page="app"]')?.textContent ?? '{}')
        const box = document.querySelector('[data-unsafe-banners]')

        return { shared: data.props?.unsafeBanners ?? [], shown: box ? box.innerText : '' }
    })

    for (const banner of shared) {
        assert.ok(normalise(shown).includes(normalise(banner)), `${where}: the unsafe-mode banner "${banner}" is not shown`)
    }

    if (process.env.DOCUP_EXPECT_UNSAFE_BANNER === '1') {
        assert.ok(shared.length > 0, `${where}: an unsafe mode is on and no banner was shared`)
    }
}

test('a person signs in through the rendered login page and lands on a page that answers 200', { skip, timeout: 120_000 }, async () => {
    const person = fixture()

    await withPage(async (page, redirects) => {
        const login = await page.goto(url('/login'))
        assert.equal(login.status(), 200)
        await assertBanners(page, '/login')

        // §8.14.12: the installation's branding is RENDERED. Its theme tokens
        // reach the page as custom properties and the submit button wears
        // the brand colour.
        const branding = await page.locator('[data-installation-branding]').evaluate((root) => {
            const probe = document.createElement('span')
            probe.style.backgroundColor = 'var(--docup-color-brand-primary)'
            root.append(probe)
            const token = getComputedStyle(probe).backgroundColor
            probe.remove()

            return {
                token,
                declared: getComputedStyle(root).getPropertyValue('--docup-color-brand-primary').trim(),
                button: getComputedStyle(root.querySelector('button[type=submit]')).backgroundColor,
            }
        })
        assert.notEqual(branding.declared, '', 'the installation theme reached the page')
        // 🛑 RM-74: the tokens once arrived as `[object Object]`. The button
        // and the token then both resolved to transparent, and the equality
        // below held with no colour on either side.
        assert.doesNotMatch(branding.declared, /object/, 'the brand token is a colour, not a serialised object')
        assert.notEqual(branding.token, 'rgba(0, 0, 0, 0)', 'the brand token resolves to a colour')
        assert.equal(branding.button, branding.token, 'the submit button wears the installation brand colour')

        await page.fill('#email', person.email)
        await page.fill('#password', person.password)
        await Promise.all([
            page.waitForURL((target) => target.pathname === '/dashboard', { timeout: 30_000 }),
            page.click('button[type=submit]'),
        ])
        await page.getByText(person.organisation.name).waitFor()

        // A full load of where the journey ended, rather than Inertia's
        // client-side render of it.
        const landing = await page.goto(url('/dashboard'))
        assert.equal(landing.status(), 200)
        await assertBanners(page, '/dashboard')

        const seen = redirects.map((line) => line.split(' -> ')[1])
        assert.equal(new Set(seen).size, seen.length, `a redirect repeated:\n${redirects.join('\n')}`)
        assert.ok(redirects.length <= 3, `too many redirects:\n${redirects.join('\n')}`)

        // Every organisation listed opens.
        await Promise.all([
            page.waitForURL((target) => target.pathname === `/o/${person.organisation.slug}/projects`, { timeout: 30_000 }),
            page.getByRole('link', { name: /./ }).first().click(),
        ])
        const projects = await page.goto(url(`/o/${person.organisation.slug}/projects`))
        assert.equal(projects.status(), 200)
        await assertBanners(page, 'the organisation\'s projects')
    })
})

test('a wrong password leaves the person on the login page with the error and an empty password field', { skip, timeout: 120_000 }, async () => {
    const person = fixture()

    await withPage(async (page) => {
        await page.goto(url('/login'))
        await page.fill('#email', person.email)
        await page.fill('#password', `${person.password}-wrong`)
        await page.click('button[type=submit]')

        await page.locator('#email-error').waitFor({ timeout: 30_000 })
        assert.equal(new URL(page.url()).pathname, '/login')
        assert.equal(await page.inputValue('#password'), '')
    })
})
