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
 * Caddy leg (`DOCUP_HTTPS_PORT`). The nginx leg declares `none`. Each browser
 * goes through a proxy that joins `.localhost` port 443 to that port and
 * reads nothing, so it asks for the very URLs a reader's browser asks for and
 * follows every redirect itself. Caddy's certificate for `.localhost` names
 * comes from its own local CA, which this throwaway browser context is told
 * to accept.
 *
 * 🛑 In Chromium, Firefox and WebKit, with third-party cookies refused where
 * the browser has a switch for it (§18.10): whether the cookies set on the
 * way back from the dashboard are kept, and sent, is each browser's decision.
 * The two hosts are different sites, so a browser that treated them as third
 * parties to each other would send the reader round again.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { execSync } from 'node:child_process'
import { request as httpRequest, createServer } from 'node:http'
import { connect } from 'node:net'
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { chromium, firefox, webkit } from 'playwright-core'
import { measureContrast, problems } from './contrast.mjs'
import { tabTo } from './dashboard-pages.mjs'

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

const executablePath = process.env.DOCUP_BROWSER_EXECUTABLE

/*
 * Each engine, refusing third-party cookies where it has a setting for it.
 * Chrome reads its own from the profile, and no command-line flag does the
 * same: `--test-third-party-cookie-phaseout` leaves them allowed.
 */
const browsers = {
    Chromium: [chromium, executablePath ? { executablePath } : { channel: 'chrome' }],
    Firefox: [firefox, { firefoxUserPrefs: { 'network.cookie.cookieBehavior': 1 } }],
    WebKit: [webkit, {}],
}

/** A throwaway profile with Chrome's "block third-party cookies" on. The others ignore the file. */
function strictProfile() {
    const profile = mkdtempSync(join(tmpdir(), 'docup-reader-'))
    mkdirSync(join(profile, 'Default'))
    writeFileSync(join(profile, 'Default', 'Preferences'), JSON.stringify({ profile: { cookie_controls_mode: 1 } }))

    return profile
}

/** Joins `*.localhost:443` to the edge's TLS port, and refuses everywhere else. */
async function edgeProxy() {
    const sockets = new Set()
    const proxy = createServer((_, response) => response.writeHead(502).end())

    proxy.on('connect', (request, client, head) => {
        sockets.add(client)
        client.on('error', () => client.destroy())

        if (!/\.localhost:443$/.test(request.url ?? '')) {
            client.end('HTTP/1.1 502 Bad Gateway\r\n\r\n')

            return
        }

        const upstream = connect(Number(tlsPort), '127.0.0.1', () => {
            client.write('HTTP/1.1 200 Connection Established\r\n\r\n')
            upstream.write(head)
            upstream.pipe(client)
            client.pipe(upstream)
        })
        sockets.add(upstream)
        upstream.on('error', () => client.destroy())
    })

    await new Promise((resolve) => proxy.listen(0, '127.0.0.1', resolve))

    return {
        server: `http://127.0.0.1:${proxy.address().port}`,
        close: () => {
            sockets.forEach((socket) => socket.destroy())
            proxy.close()
        },
    }
}

async function withReaderBrowser(name, run) {
    const [engine, options] = browsers[name]
    const proxy = await edgeProxy()
    const profile = strictProfile()
    const context = await engine.launchPersistentContext(profile, {
        ...options,
        ignoreHTTPSErrors: true,
        proxy: { server: proxy.server },
    }).catch((error) => {
        proxy.close()
        throw error
    })

    try {
        const tab = await context.newPage()
        const trail = []
        // Every request, not only navigations: its URL, all its headers and its body (RM-772, B69-9).
        const requests = []

        tab.on('request', (request) => {
            if (request.isNavigationRequest()) {
                trail.push({ url: request.url(), headers: request.headers() })
            }

            requests.push(request.allHeaders().then((headers) => ({ url: request.url(), headers, body: request.postData() ?? '' })))
        })
        tab.on('response', (response) => {
            const entry = trail.find((t) => t.url === response.url() && t.answer === undefined)

            if (entry) {
                entry.answer = `${response.status()} ${response.headers().location ?? ''}`
            }
        })
        tab.on('requestfailed', (request) => trail.push({ url: request.url(), answer: `failed: ${request.failure()?.errorText}` }))

        try {
            await run(tab, context, trail, requests)
        } catch (error) {
            // What the browser asked for and what it was answered, so a red
            // run says where the journey left the path it should take.
            console.error(`navigations:\n${trail.map((t) => `  ${t.url} -> ${t.answer ?? '(no answer)'}`).join('\n')}`)
            throw error
        }
    } finally {
        await context.close()
        proxy.close()
        rmSync(profile, { recursive: true, force: true, maxRetries: 5 })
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

/** Two labels: `localhost` is a public suffix to a browser, so this is the site it compares. */
const siteOf = (host) => host.split('.').slice(-2).join('.')

/** The whole journey is made without a mouse (WCAG 2.1.1). */
async function followByKeyboard(tab, link) {
    await tabTo(tab, link)
    await tab.keyboard.press('Enter')
}

/** Arrive at `page` by following a link on another site, as from a search result or a chat. */
async function arriveFromElsewhere(tab, page) {
    const elsewhere = 'https://elsewhere.localhost/'
    await tab.route(elsewhere, (route) => route.fulfill({ contentType: 'text/html', body: `<a href="${page}">the documentation</a>` }))
    await tab.goto(elsewhere)

    const [response] = await Promise.all([
        tab.waitForResponse((answer) => answer.url() === page && answer.request().isNavigationRequest()),
        followByKeyboard(tab, 'a'),
    ])
    // The answer arrives before the browser shows it.
    await tab.waitForURL(page)

    return response
}

/**
 * Whether a frame from another site can keep a cookie here: the strictness the
 * journey is meant to survive. A refusal also shows that this browser counts
 * two `.localhost` names as two sites.
 */
async function keepsThirdPartyCookies(context) {
    const tab = await context.newPage()
    await tab.route('https://framed.localhost/', (route) => route.fulfill({ contentType: 'text/html', body: '<p>framed</p>' }))
    await tab.route('https://embedding.localhost/', (route) => route.fulfill({
        contentType: 'text/html',
        body: '<iframe src="https://framed.localhost/"></iframe>',
    }))
    await tab.goto('https://embedding.localhost/')

    const kept = await tab.frames().find((frame) => frame.url() === 'https://framed.localhost/').evaluate(() => {
        document.cookie = 'probe=1; SameSite=None; Secure'

        return document.cookie.includes('probe=1')
    })
    await tab.close()

    return kept
}

for (const browser of Object.keys(browsers)) test(`a reader signs in once with the password, in ${browser}, and later requests carry no password`, { skip, timeout: 180_000 }, async (t) => {
    const reader = fixture()
    const page = `https://${reader.host}/en/latest/`

    await withReaderBrowser(browser, async (tab, context, trail, requests) => {
        const lenient = await keepsThirdPartyCookies(context)
        t.diagnostic(`${browser} ${lenient ? 'keeps' : 'refuses'} third-party cookies`)
        assert.ok(!lenient || browser === 'WebKit', `${browser} was meant to refuse third-party cookies`)

        // 1. Anonymous: DocUp's 401 page, with a way in and no credential form (§8.14.12).
        const challenged = await arriveFromElsewhere(tab, page)
        assert.equal(challenged.status(), 401)
        assert.match(challenged.headers()['content-type'] ?? '', /^text\/html/)

        const html = await tab.content()
        assert.ok(!html.includes('type="password"'), '🛑 the documentation host never presents a credential form')
        assert.ok(!html.includes('PASSWORDED-READER-MARKER'), '🛑 the content is not in the challenge')

        // 2. The way in: to the dashboard host's password form.
        await Promise.all([
            tab.waitForURL((url) => url.hostname !== reader.host && url.pathname === '/_/auth/password', { timeout: 30_000 }),
            followByKeyboard(tab, 'a[href^="/_/auth/start"]'),
        ])

        assert.notEqual(siteOf(new URL(tab.url()).hostname), siteOf(reader.host), '🛑 one site would prove nothing about cookies between two')

        const field = tab.locator('input[type=password]')
        await field.waitFor({ timeout: 30_000 })
        assert.equal(await tab.locator('input[type=email], input[name=username]').count(), 0, 'a password binding asks for no username')

        // RM-698 (§9.5.1): the form meets WCAG 2.2 AA contrast in both schemes; it failed in dark.
        for (const colorScheme of ['light', 'dark']) {
            await tab.emulateMedia({ colorScheme })
            assert.deepEqual(problems(`/_/auth/password (${colorScheme})`, await measureContrast(tab)), [])
        }

        await tab.emulateMedia({ colorScheme: 'light' })

        // 3. The password, once. The journey ends on the page itself.
        await tabTo(tab, 'input[type=password]')
        await tab.keyboard.type(reader.password)
        await Promise.all([
            tab.waitForURL((url) => url.hostname === reader.host && url.pathname === '/en/latest/', { timeout: 60_000 }),
            tab.keyboard.press('Enter'),
        ])
        await tab.getByText('PASSWORDED-READER-MARKER').waitFor({ timeout: 30_000 })

        // 4. The session holds it: a reload is admitted, and no request after
        //    the form carries the password, in any header or cookie.
        const signedInAt = requests.length
        const again = await tab.reload()
        assert.equal(again.status(), 200)
        assert.ok(await tab.getByText('PASSWORDED-READER-MARKER').isVisible())

        /*
         * 🛑 Every request after the form, in its URL, every header and its
         * body, and in the forms a password takes on the wire: as typed,
         * percent-encoded, base64 on its own, and inside a Basic credential,
         * which is base64 of `user:password` and so never contains the
         * password's own base64. RM-51's defect was that last one, and a
         * substring check of navigation headers could not see it.
         */
        const forms = [reader.password, encodeURIComponent(reader.password), Buffer.from(reader.password).toString('base64')]
        const carries = (text) => {
            const basic = /Basic\s+([A-Za-z0-9+/=]+)/i.exec(text)

            return forms.some((form) => text.includes(form))
                || (basic !== null && Buffer.from(basic[1], 'base64').toString('utf8').includes(reader.password))
        }

        for (const request of await Promise.all(requests.slice(signedInAt))) {
            assert.ok(!carries(request.url), `🛑 ${request.url} carried the password in its URL`)
            assert.ok(!carries(request.body), `🛑 ${request.url} carried the password in its body`)

            for (const [name, value] of Object.entries(request.headers)) {
                assert.ok(!carries(String(value)), `🛑 ${request.url} carried the password in ${name}`)
            }
        }

        // 5. §18.10: following a link from another site is still signed in,
        //    at once and with no second trip to the dashboard.
        const followed = await arriveFromElsewhere(tab, page)
        assert.equal(followed.status(), 200, '🛑 the session cookie was not sent from a link on another site')

        for (const cookie of await context.cookies()) {
            assert.ok(!cookie.value.includes(reader.password), `🛑 the cookie ${cookie.name} holds the password`)
        }
    })

    // 6. A program asking for the same page gets problem+json, not the HTML page (§8.12.24).
    const machine = await machineGet(reader.host, '/en/latest/')
    assert.equal(machine.status, 401)
    assert.equal(machine.headers['content-type'], 'application/problem+json')
    assert.ok(!machine.body.includes('<html'), 'a program is answered with no HTML')
    assert.equal(JSON.parse(machine.body).status, 401)
})
