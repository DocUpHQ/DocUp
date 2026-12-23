// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
/*
 * The dashboard pages the real-browser accessibility tests sweep, and how to
 * reach them (§9.5.1, RM-74). One list, so a page added for one test is swept
 * by all of them.
 *
 * Environment:
 *
 *   DOCUP_BROWSER_BASE     the dashboard origin.
 *   DOCUP_CONTRAST_SEED    a command printing tests/Browser/seed-contrast.php's JSON.
 *
 * Without them the tests SKIP, and with DOCUP_E2E=1 they FAIL instead.
 */
import assert from 'node:assert/strict'
import { execSync } from 'node:child_process'
import { chromium } from 'playwright-core'

export const base = process.env.DOCUP_BROWSER_BASE
const seed = process.env.DOCUP_CONTRAST_SEED
const required = process.env.DOCUP_E2E === '1'
export const skip =
  !required && (!base || !seed) ? 'DOCUP_BROWSER_BASE and DOCUP_CONTRAST_SEED are not set' : false

export const contextOptions = { reducedMotion: 'reduce' }

export const url = (path) => new URL(path, base).href

export function seedFixture() {
  assert.ok(base && seed, 'DOCUP_E2E=1 needs DOCUP_BROWSER_BASE and DOCUP_CONTRAST_SEED')

  const lines = execSync(seed, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] })
    .trim()
    .split('\n')

  return JSON.parse(lines[lines.length - 1])
}

export function launch() {
  const executablePath = process.env.DOCUP_BROWSER_EXECUTABLE

  return chromium.launch(executablePath ? { executablePath } : { channel: 'chrome' })
}

/*
 * Every dashboard page reachable with this fixture. The guest pages come
 * first, before the session exists. A page answering anything but 200 fails
 * the test rather than being skipped: a sweep that drops a page quietly
 * shrinks to whatever still renders.
 */
export function pagesFor(person) {
  const org = `/o/${person.organisation.slug}`
  const project = `${org}/projects/${person.project.slug}`

  return {
    guest: [
      // RM-625: the signed-out front page, under the dashboard's own policy.
      '/',
      '/login',
      '/forgot-password',
      '/reset-password/not-a-token',
      `/invitations/${person.invitation}`,
    ],
    signedIn: [
      '/dashboard',
      '/account/two-factor',
      '/user/confirm-password',
      '/installation/audit-export',
      '/installation/organisations',
      '/installation/health',
      '/installation/mcp',
      '/account',
      `${org}/projects`,
      `${org}/new-project`,
      `${org}/search?q=handbook`,
      `${org}/repositories`,
      `${org}/members`,
      `${org}/webhooks`,
      `${org}/domains`,
      `${org}/teams`,
      `${org}/tokens`,
      `${org}/agents`,
      `${org}/agents/usage`,
      `${org}/audit`,
      project,
      `${project}/versions`,
      `${project}/builds`,
      `${project}/builds/${person.build}`,
      `${project}/domains`,
      `${project}/access`,
      `${project}/analytics`,
      `${project}/reader-chrome`,
      `${project}/search`,
      `${project}/theme`,
      `${project}/policy/simulate`,
    ],
  }
}

/**
 * Whether a path is where signing in lands (RM-329): the organisation the
 * person last worked in or their only one, or the list when there is a
 * choice to make.
 */
export const landed = (pathname) => pathname === '/dashboard' || /^\/o\/[^/]+$/.test(pathname)

export async function signIn(page, person) {
  await page.goto(url('/login'))
  await page.fill('#email', person.email)
  await page.fill('#password', person.password)
  await Promise.all([
    page.waitForURL((target) => landed(target.pathname), { timeout: 30_000 }),
    page.click('button[type=submit]'),
  ])
}

/**
 * Press Tab until the focus is on `selector`, as a person without a mouse
 * would, and fail when it never gets there.
 */
export async function tabTo(page, selector) {
  const there = () =>
    page.evaluate((wanted) => document.activeElement?.matches(wanted) ?? false, selector)

  await page.locator(selector).first().waitFor({ timeout: 30_000 })

  for (let presses = 0; presses < 150; presses++) {
    if (await there()) {
      return
    }

    await page.keyboard.press('Tab')
  }

  assert.fail(`150 presses of Tab never reached ${selector} on ${new URL(page.url()).pathname}`)
}
