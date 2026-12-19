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
import { landed } from './dashboard-pages.mjs'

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
            // RM-329: the person's organisation, or the list when there is a choice.
            page.waitForURL((target) => landed(target.pathname), { timeout: 30_000 }),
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

        // Every organisation listed opens. The link is the one in the
        // organisation's own row of the page's content: since RM-318 the
        // dashboard frame comes first, and its first link ("Organisations")
        // leads back to this page, so "the first link" waited here for 30s.
        await Promise.all([
            page.waitForURL((target) => target.pathname === `/o/${person.organisation.slug}`, { timeout: 30_000 }),
            page.locator('main li', { hasText: person.organisation.name }).getByRole('link').click(),
        ])
        const projects = await page.goto(url(`/o/${person.organisation.slug}/projects`))
        assert.equal(projects.status(), 200)
        await assertBanners(page, 'the organisation\'s projects')

        // 🛑 RM-330: signing out from the account menu loads the sign-in
        // page and says so. It used to draw the public index in Inertia's
        // full-screen overlay over the dashboard just left.
        await page.locator('[data-shell-account]').click()
        await Promise.all([
            page.waitForURL((target) => target.pathname === '/login', { timeout: 30_000 }),
            page.locator('[data-shell-sign-out]').click(),
        ])
        await page.locator('[data-signed-out-toast]').waitFor({ timeout: 30_000 })
        assert.equal(await page.locator('iframe').count(), 0, 'a page was drawn in an overlay')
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

/*
 * 🛑 RM-280: the ways back in. The feature tests post to these routes with the
 * right fields, and every one passed while no page could be submitted. So
 * these fill in what a person sees and nothing else.
 */
async function signIn(page, email, password) {
    await page.goto(url('/login'))
    await page.fill('#email', email)
    await page.fill('#password', password)
    await page.click('button[type=submit]')
}

const lands = (page, path) => page.waitForURL((target) => target.pathname === path, { timeout: 30_000 })

// RM-329: signing in lands in the person's organisation, or on the list of them.
const signedIn = (page) => page.waitForURL((target) => landed(target.pathname), { timeout: 30_000 })

test('a person who forgot their password asks for a link, sets a new one and signs in with it', { skip, timeout: 120_000 }, async () => {
    const person = fixture()
    // The seed's password is lower-case hex; the suffix adds the upper case,
    // number and symbol the policy asks for (RM-327).
    const fresh = `${person.password}-Changed-1`

    await withPage(async (page) => {
        await page.goto(url('/forgot-password'))
        await page.fill('#email', person.email)
        await page.click('button[type=submit]')
        await page.getByRole('status').waitFor()

        // A used or invented link says so, and offers another.
        await page.goto(url(`/reset-password/not-a-token?email=${encodeURIComponent(person.email)}`))
        await page.fill('#password', fresh)
        await page.fill('#password_confirmation', fresh)
        await page.click('button[type=submit]')
        await page.getByRole('alert').getByRole('link').waitFor()
    })

    // Asking for a link replaces the one the fixture made, so this one is new.
    const another = fixture()

    await withPage(async (page) => {
        await page.goto(url(`/reset-password/${another.reset_token}?email=${encodeURIComponent(another.email)}`))
        await page.fill('#password', fresh)
        await page.fill('#password_confirmation', `${fresh}-typo`)
        await page.click('button[type=submit]')
        await page.locator('#password-error').waitFor()

        await page.fill('#password', fresh)
        await page.fill('#password_confirmation', fresh)
        await page.click('button[type=submit]')
        await lands(page, '/login')

        await signIn(page, another.email, fresh)
        await signedIn(page)
    })
})

test('a person confirms their password, and a wrong one is said to be wrong', { skip, timeout: 120_000 }, async () => {
    const person = fixture()

    await withPage(async (page) => {
        await signIn(page, person.email, person.password)
        await signedIn(page)
        await page.goto(url('/user/confirm-password'))
        // RM-329: the shell remembers the person's organisation, so its
        // search form is on this page too; the confirmation's own button is
        // the one in the form that holds the password.
        const confirm = 'form:has(#password) button[type=submit]'
        await page.fill('#password', `${person.password}-wrong`)
        await page.click(confirm)
        await page.locator('#password-error').waitFor()

        await page.fill('#password', person.password)
        await page.click(confirm)
        await signedIn(page)
    })
})

test('a person without their phone signs in with a recovery code', { skip, timeout: 120_000 }, async () => {
    const person = fixture()

    await withPage(async (page) => {
        await signIn(page, person.two_factor.email, person.password)
        await lands(page, '/two-factor-challenge')

        await page.fill('#code', '000000')
        await page.click('button[type=submit]')
        await page.locator('#code-error').waitFor()

        await page.locator('summary').click()
        await page.fill('#recovery_code', 'not-a-code')
        await page.click('button[type=submit]')
        await page.locator('#recovery_code-error').waitFor()

        await page.fill('#recovery_code', person.two_factor.recovery_code)
        await page.click('button[type=submit]')
        await signedIn(page)
    })
})
