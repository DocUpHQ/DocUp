// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
/*
 * 🛑 Connecting an AI application, in a real browser (RM-362, SPEC 8.24.11).
 *
 * ClientApprovalTest proves each step through the kernel. Only a browser
 * proves the whole: that the sign-in keeps the request, that the consent form
 * posts, and that its redirect leaves DocUp for the application, which a
 * content security policy or an XHR would stop.
 *
 * The application is this test. It listens on a loopback port nobody
 * registered, as RFC 8252 has a native application do, and it exchanges the
 * code it is sent for a token that the endpoint then accepts. The reader uses
 * no mouse (WCAG 2.1.1).
 *
 * Environment:
 *
 *   DOCUP_BROWSER_BASE         the dashboard origin.
 *   DOCUP_AGENT_CONSENT_SEED   a command printing tests/Browser/seed-agent-consent.php's JSON.
 *
 * Without them the test SKIPS, and with DOCUP_E2E=1 it FAILS instead.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { execSync } from 'node:child_process'
import { createHash, randomBytes } from 'node:crypto'
import { createServer } from 'node:http'
import { base, contextOptions, launch, tabTo, url } from './dashboard-pages.mjs'

const seed = process.env.DOCUP_AGENT_CONSENT_SEED
const required = process.env.DOCUP_E2E === '1'
const skip =
  !required && (!base || !seed)
    ? 'DOCUP_BROWSER_BASE and DOCUP_AGENT_CONSENT_SEED are not set'
    : false

function fixture() {
  assert.ok(base && seed, 'DOCUP_E2E=1 needs DOCUP_BROWSER_BASE and DOCUP_AGENT_CONSENT_SEED')

  const lines = execSync(seed, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] })
    .trim()
    .split('\n')

  return JSON.parse(lines[lines.length - 1])
}

/** The application's own listener, on whatever port is free. */
async function application() {
  const server = createServer((request, response) => {
    response.writeHead(200, { 'Content-Type': 'text/html' })
    response.end('<title>Connected</title><p>You can close this window.</p>')
  })
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve))

  return {
    redirect: `http://127.0.0.1:${server.address().port}/callback`,
    close: () => server.close(),
  }
}

const base64url = (bytes) => bytes.toString('base64url')

/** Open the application's sign-in link and arrive at the consent screen, by keyboard. */
async function reachConsent(page, person, redirect, verifier) {
  const query = new URLSearchParams({
    response_type: 'code',
    client_id: person.client,
    redirect_uri: redirect,
    code_challenge: base64url(createHash('sha256').update(verifier).digest()),
    code_challenge_method: 'S256',
    resource: person.resource,
    scope: 'docs:read',
    state: 'from-the-application',
  })
  await page.goto(url(`/oauth/authorize?${query}`))
  await page.waitForURL((at) => at.pathname === '/oauth/authorize/sign-in')
  assert.match(await page.locator('main').innerText(), new RegExp(person.organisation))

  await tabTo(page, 'a[data-kind="docup"]')
  await page.keyboard.press('Enter')
  await page.waitForURL((at) => ['/login', '/oauth/authorize/consent'].includes(at.pathname))

  if (new URL(page.url()).pathname === '/login') {
    await page.locator('#email').fill(person.email)
    await page.locator('#password').fill(person.password)
    await page.keyboard.press('Enter')
    await page.waitForURL((at) => at.pathname === '/oauth/authorize/consent', { timeout: 30_000 })
  }

  await page.locator('[data-testid="consent-facts"]').waitFor()
}

/** Press one of the consent screen's buttons, and return what the application was sent. */
async function answer(page, decision) {
  await tabTo(page, `button[name=decision][value=${decision}]`)
  await Promise.all([
    page.waitForURL((at) => at.hostname === '127.0.0.1', { timeout: 30_000 }),
    page.keyboard.press('Enter'),
  ])

  return new URL(page.url()).searchParams
}

test(
  'a reader connects an AI application, and can refuse one, without a mouse',
  { skip, timeout: 180_000 },
  async () => {
    const person = fixture()
    const app = await application()
    const browser = await launch()

    try {
      const page = await (await browser.newContext(contextOptions)).newPage()
      const verifier = base64url(randomBytes(48))

      // 1. The reader learns what they are agreeing to, and nothing is chosen for them.
      await reachConsent(page, person, app.redirect, verifier)
      const facts = await page.locator('[data-testid="consent-facts"]').innerText()
      assert.match(facts, new RegExp(person.application))
      assert.match(facts, new RegExp(person.organisation))
      assert.match(facts, /127\.0\.0\.1/, 'where the answer goes')
      assert.ok(
        await page.evaluate(() => document.activeElement === document.body),
        '🛑 no button has the focus, so Enter agrees to nothing',
      )

      // 2. They allow it, and the browser leaves for the application with a code.
      const allowed = await answer(page, 'allow')
      assert.equal(allowed.get('state'), 'from-the-application')
      assert.equal(allowed.get('iss'), new URL(person.resource).origin)
      assert.ok(allowed.get('code'), 'the application was sent a code')

      // 3. The code is worth a token, and the token is a reader the endpoint knows.
      const token = await page.request.post(url('/oauth/token'), {
        form: {
          grant_type: 'authorization_code',
          code: allowed.get('code'),
          redirect_uri: app.redirect,
          client_id: person.client,
          code_verifier: verifier,
          resource: person.resource,
        },
      })
      assert.equal(token.status(), 200, await token.text())
      const listed = await page.request.post(url(new URL(person.resource).pathname), {
        headers: {
          Authorization: `Bearer ${(await token.json()).access_token}`,
          'MCP-Protocol-Version': '2026-07-28',
          'Mcp-Method': 'tools/list',
        },
        data: {
          jsonrpc: '2.0',
          id: 1,
          method: 'tools/list',
          params: { _meta: { 'io.modelcontextprotocol/protocolVersion': '2026-07-28' } },
        },
      })
      assert.equal(listed.status(), 200, await listed.text())

      // 4. Already signed in, they are asked again all the same, and may refuse.
      await reachConsent(page, person, app.redirect, base64url(randomBytes(48)))
      const refused = await answer(page, 'refuse')
      assert.equal(refused.get('error'), 'access_denied')
      assert.equal(refused.get('code'), null)

      // 5. The application is on their account, where they can end it.
      await page.goto(url('/account'))
      const row = page.locator(`[data-agent="${person.application}"]`)
      await row.waitFor()
      await row.locator('button').click()
      await page.locator('[role=alertdialog] button').last().click()
      await row.waitFor({ state: 'detached', timeout: 30_000 })
    } finally {
      await browser.close()
      app.close()
    }
  },
)
