/*
 * 🛑 A passworded reader, in a real browser (RM-25): the first exit criterion of
 * the reader's way in, which PasswordSignInTest proves request by request
 * through the kernel and only a browser can prove as a reader meets it.
 *
 * An anonymous reader opens a passworded page and is shown DocUp's 401 page,
 * with a way in and no form. They follow it to the password form on the
 * dashboard host, submit the password once, and land on the page. A reload
 * then carries a session and no password. A program asking for the same page
 * gets problem+json, through the same edge.
 *
 * The journey is https throughout, by design: ReaderHandoff builds https URLs,
 * and the reader cookies are `__Host-`, which a browser keeps only from a
 * secure origin. So it needs an edge that terminates TLS, which in CI is the
 * Caddy leg (`DOCUP_HTTPS_PORT`). The nginx leg declares `none`. Chrome is told to reach every `.localhost`
 * name's port 443 at that port, so the browser asks for the very URLs a
 * reader's browser asks for and follows every redirect itself. Nothing
 * stands between them. Caddy's certificate for `.localhost` names comes from
 * its own local CA, which this throwaway browser context is told to accept.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { execSync } from 'node:child_process'
import { request as httpRequest } from 'node:http'
import { chromium } from 'playwright-core'

const base = process.env.DOCUP_BROWSER_BASE
const tlsPort = process.env.DOCUP_BROWSER_TLS_PORT
const seed = process.env.DOCUP_PASSWORD_READER_SEED
const required = process.env.DOCUP_E2E === '1'
// An edge leg that terminates no TLS says so by name (`none`), in the gate's
// matrix, rather than by leaving the port unset: an unset port under
// DOCUP_E2E=1 is a failure, so a leg cannot drop this test by omission.
const skip = tlsPort === 'none'
    ? 'this edge terminates no TLS, and the reader journey is https throughout'
    : !required && (!base || !tlsPort || !seed)
        ? 'DOCUP_BROWSER_BASE, DOCUP_BROWSER_TLS_PORT and DOCUP_PASSWORD_READER_SEED are not set'
        : false

function fixture() {
    assert.ok(base && tlsPort && seed, 'DOCUP_E2E=1 needs DOCUP_BROWSER_BASE, DOCUP_BROWSER_TLS_PORT and DOCUP_PASSWORD_READER_SEED')

    const lines = execSync(seed, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] }).trim().split('\n')

    return JSON.parse(lines[lines.length - 1])
}

/** The edge's own plain-http address, for the program's request. */
const edge = () => new URL(base)

async function withReaderBrowser(run) {
    const executablePath = process.env.DOCUP_BROWSER_EXECUTABLE
    const args = [`--host-resolver-rules=MAP *.localhost:443 127.0.0.1:${tlsPort}`]
    const browser = await chromium.launch(executablePath ? { executablePath, args } : { channel: 'chrome', args })

    try {
        const context = await browser.newContext({ ignoreHTTPSErrors: true })
        const tab = await context.newPage()
        const trail = []

        tab.on('request', (request) => {
            if (request.isNavigationRequest()) {
                trail.push({ url: request.url(), headers: request.headers() })
            }
        })
        tab.on('response', (response) => {
            const entry = trail.find((t) => t.url === response.url() && t.answer === undefined)

            if (entry) {
                entry.answer = `${response.status()} ${response.headers().location ?? ''}`
            }
        })
        tab.on('requestfailed', (request) => trail.push({ url: request.url(), answer: `failed: ${request.failure()?.errorText}` }))

        try {
            await run(tab, context, trail)
        } catch (error) {
            // What the browser asked for and what it was answered, so a red
            // run says where the journey left the path it should take.
            console.error(`navigations:\n${trail.map((t) => `  ${t.url} -> ${t.answer ?? '(no answer)'}`).join('\n')}`)
            throw error
        }
    } finally {
        await browser.close()
    }
}

/** A plain HTTP GET to the edge for `host`, as a program would make it. */
function machineGet(host, path) {
    return new Promise((resolve, reject) => {
        const request = httpRequest({
            hostname: edge().hostname,
            port: edge().port,
            path,
            headers: { Host: host, Accept: 'application/json' },
        }, (response) => {
            let body = ''
            response.setEncoding('utf8')
            response.on('data', (chunk) => { body += chunk })
            response.on('end', () => resolve({ status: response.statusCode, headers: response.headers, body }))
        })
        request.on('error', reject)
        request.end()
    })
}

test('a reader signs in once with the password, in a browser, and later requests carry no password', { skip, timeout: 180_000 }, async () => {
    const reader = fixture()
    const page = `https://${reader.host}/en/latest/`

    await withReaderBrowser(async (tab, context, trail) => {
        // 1. Anonymous: DocUp's 401 page, with a way in and no credential form (§8.14.12).
        const challenged = await tab.goto(page)
        assert.equal(challenged.status(), 401)
        assert.match(challenged.headers()['content-type'] ?? '', /^text\/html/)

        const html = await tab.content()
        assert.ok(!html.includes('type="password"'), '🛑 the documentation host never presents a credential form')
        assert.ok(!html.includes('PASSWORDED-READER-MARKER'), '🛑 the content is not in the challenge')

        // 2. The way in: to the dashboard host's password form.
        await Promise.all([
            tab.waitForURL((url) => url.hostname !== reader.host && url.pathname === '/_/auth/password', { timeout: 30_000 }),
            tab.click('a[href^="/_/auth/start"]'),
        ])

        const field = tab.locator('input[type=password]')
        await field.waitFor({ timeout: 30_000 })
        assert.equal(await tab.locator('input[type=email], input[name=username]').count(), 0, 'a password binding asks for no username')

        // 3. The password, once. The journey ends on the page itself.
        await field.fill(reader.password)
        await Promise.all([
            tab.waitForURL((url) => url.hostname === reader.host && url.pathname === '/en/latest/', { timeout: 60_000 }),
            field.press('Enter'),
        ])
        await tab.getByText('PASSWORDED-READER-MARKER').waitFor({ timeout: 30_000 })

        // 4. The session holds it: a reload is admitted, and no request after
        //    the form carries the password, in any header or cookie.
        const signedInAt = trail.length
        const again = await tab.reload()
        assert.equal(again.status(), 200)
        assert.ok(await tab.getByText('PASSWORDED-READER-MARKER').isVisible())

        for (const request of trail.slice(signedInAt)) {
            for (const [name, value] of Object.entries(request.headers ?? {})) {
                assert.ok(!String(value).includes(reader.password), `🛑 ${request.url} carried the password in ${name}`)
            }
        }

        for (const cookie of await context.cookies()) {
            assert.ok(!cookie.value.includes(reader.password), `🛑 the cookie ${cookie.name} holds the password`)
        }
    })

    // 5. A program asking for the same page gets problem+json, not the HTML page (§8.12.24).
    const machine = await machineGet(reader.host, '/en/latest/')
    assert.equal(machine.status, 401)
    assert.equal(machine.headers['content-type'], 'application/problem+json')
    assert.ok(!machine.body.includes('<html'), 'a program is answered with no HTML')
    assert.equal(JSON.parse(machine.body).status, 401)
})
