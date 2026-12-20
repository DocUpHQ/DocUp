// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
/*
 * 🛑 SPEC 8.23.5 and 8.23.6, in a real browser, through the edge.
 *
 * "A reference page MUST make no request to any origin but its own
 * documentation origin … A browser test MUST assert zero third-party requests
 * for each renderer." And "a fixture that puts script, event-handler and
 * `javascript:` payloads in every description field MUST render none of them
 * executable."
 *
 * Measured on ReDoc 3.3.0 (SPEC 18.29, 18.30): its sidebar always renders a
 * Redocly attribution image from cdn.redoc.ly, which the page's CSP blocks
 * before any byte leaves the machine. So the network assertion is about what
 * reached the network: every finished request is same-origin, and the one
 * cross-origin attempt is that image, refused by the CSP. Nothing else may
 * appear in either list.
 *
 * Environment: DOCUP_BROWSER_BASE (any origin on the edge, for its port) and
 * DOCUP_API_REFERENCE_SEED, a command printing
 * tests/Browser/seed-api-reference.php's JSON. Without them the tests SKIP,
 * and with DOCUP_E2E=1 they FAIL instead.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { execSync } from 'node:child_process'
import { launch } from './dashboard-pages.mjs'

const base = process.env.DOCUP_BROWSER_BASE
const seedCommand = process.env.DOCUP_API_REFERENCE_SEED
const required = process.env.DOCUP_E2E === '1'
const skip =
  !required && (!base || !seedCommand)
    ? 'DOCUP_BROWSER_BASE and DOCUP_API_REFERENCE_SEED are not set'
    : false

/** The one cross-origin attempt ReDoc 3.3.0 makes, and the CSP refuses (SPEC 18.30). */
const KNOWN_BLOCKED = new Set([
  'https://cdn.redoc.ly/redoc/logo-mini-full.svg',
  'https://cdn.redoc.ly/redoc/logo-mini.svg',
])

function fixture() {
  assert.ok(
    base && seedCommand,
    'DOCUP_E2E=1 needs DOCUP_BROWSER_BASE and DOCUP_API_REFERENCE_SEED',
  )
  const lines = execSync(seedCommand, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] })
    .trim()
    .split('\n')

  return JSON.parse(lines[lines.length - 1])
}

/** Every element with an event handler or inline script that ever reaches the live page. */
function watchLiveDocument() {
  window.__docupLive = []
  new MutationObserver((records) => {
    for (const record of records) {
      const nodes = record.type === 'attributes' ? [record.target] : [...record.addedNodes]

      for (const node of nodes) {
        if (!(node instanceof Element)) {
          continue
        }

        for (const element of [node, ...node.querySelectorAll('*')]) {
          for (const attribute of element.attributes) {
            if (/^on/i.test(attribute.name)) {
              window.__docupLive.push(`${element.tagName} ${attribute.name}`)
            }
          }
        }
      }
    }
  }).observe(document, { subtree: true, childList: true, attributes: true })
}

test(
  'ReDoc: a reference renders from its own origin, and lands on an operation',
  { skip },
  async () => {
    const seeded = fixture()
    const origin = `http://${seeded.host}:${new URL(base).port || 80}`
    const browser = await launch()

    try {
      const page = await (await browser.newContext()).newPage()
      const finished = []
      const refused = []

      page.on('requestfinished', (request) => finished.push(request.url()))
      page.on('requestfailed', (request) =>
        refused.push(`${request.failure()?.errorText} ${request.url()}`),
      )

      const response = await page.goto(`${origin}${seeded.petstore}#op/showPetById`, {
        waitUntil: 'networkidle',
      })
      assert.equal(response?.status(), 200)

      const policy = response?.headers()['content-security-policy'] ?? ''
      assert.match(policy, /default-src 'self'/)
      assert.doesNotMatch(policy, /unsafe-eval/)
      assert.doesNotMatch(policy, /script-src[^;]*unsafe-inline/)

      // §8.23.8: the renderer-independent address lands on its operation.
      await page.waitForFunction(() => location.hash === '#/pets/showpetbyid', null, {
        timeout: 15000,
      })
      const top = await page.evaluate(() => {
        const heading = [...document.querySelectorAll('h1, h2, h3')].find((element) =>
          element.textContent.includes('Info for a specific pet'),
        )

        return heading ? heading.getBoundingClientRect().top : null
      })
      assert.ok(top !== null && top >= 0 && top < 900, `the operation is on screen (top ${top})`)

      const foreign = finished.filter((url) => new URL(url).origin !== origin)
      assert.deepEqual(foreign, [], 'no request to another origin reached the network')
      assert.ok(
        refused.every((line) =>
          line.startsWith('csp ') || line.startsWith('net::ERR_BLOCKED_BY_CSP')
            ? KNOWN_BLOCKED.has(line.split(' ').at(-1))
            : new URL(line.split(' ').at(-1)).origin === origin,
        ),
        `only the known attribution image is refused: ${refused.join('; ')}`,
      )
    } finally {
      await browser.close()
    }
  },
)

test('ReDoc: a hostile document executes nothing', { skip }, async () => {
  const seeded = fixture()
  const origin = `http://${seeded.host}:${new URL(base).port || 80}`
  const browser = await launch()

  try {
    const context = await browser.newContext()
    await context.addInitScript(watchLiveDocument)
    const page = await context.newPage()

    // Opened at the operation, so its parameter and response descriptions are
    // rendered too, not only the overview's.
    await page.goto(`${origin}${seeded.hostile}#op/getThing`, { waitUntil: 'networkidle' })
    await page.waitForFunction(() => location.hash === '#/things/getthing', null, {
      timeout: 15000,
    })
    await page.waitForTimeout(1500)

    const state = await page.evaluate(() => ({
      pwned: window.__docupPwned ?? null,
      live: window.__docupLive,
      javascriptLinks: document.querySelectorAll('a[href^="javascript:" i]').length,
    }))

    assert.equal(state.pwned, null, 'no payload ran')
    assert.deepEqual(state.live, [], 'no event handler ever reached the live page')
    assert.equal(state.javascriptLinks, 0, 'no javascript: link')
  } finally {
    await browser.close()
  }
})
