// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
/*
 * 🛑 Changing one's password on the Account page ends one's other sessions
 * (§8.13.3; §17 P48's second exit criterion).
 *
 * tests/Feature/Auth covers Fortify's action through the kernel. Only a
 * browser proves the Account page's form is the one that reaches it, and
 * that a second browser holding the old session is really turned away. That
 * is the case the rule exists for: somebody else signed in as you, and you
 * change the password to throw them out.
 *
 * The person is made by the seed for this run, and the new password is made
 * here, so neither reaches the repository or a log.
 * It carries an upper-case letter, a lower-case one, a symbol and a fixed digit,
 * so it meets the password policy whatever the random part turns out to be.
 *
 * Environment: see tests/Browser/dashboard-pages.mjs.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import { contextOptions, launch, seedFixture, skip, url } from './dashboard-pages.mjs'

/** Signs `page` in with the login form and waits for wherever it lands. */
async function signIn(page, email, password) {
  await page.goto(url('/login'))
  await page.fill('#email', email)
  await page.fill('#password', password)
  await page.keyboard.press('Enter')
  await page.waitForLoadState('networkidle')
}

test(
  'changing the password on the Account page ends the person’s other session',
  { skip, timeout: 180_000 },
  async () => {
    const person = seedFixture()
    const browser = await launch()
    const changed = `Walked-${randomBytes(8).toString('hex')}-7`

    try {
      const mine = await (await browser.newContext(contextOptions)).newPage()
      const theirs = await (await browser.newContext(contextOptions)).newPage()
      const failures = []
      mine.on('pageerror', (error) => failures.push(String(error)))

      await signIn(mine, person.email, person.password)
      await signIn(theirs, person.email, person.password)
      assert.equal(
        new URL(theirs.url()).pathname,
        '/dashboard',
        'the second session never signed in',
      )

      // ---- the change, from the Account page's own form
      await mine.goto(url('/account'))
      await mine.fill('#current_password', person.password)
      await mine.fill('#password', changed)
      await mine.fill('#password_confirmation', changed)
      await mine.locator('[data-password-form] button[type="submit"]').click()
      await mine.locator('[data-password-updated]').waitFor({ timeout: 30_000 })

      // ---- the session that changed it carries on
      await mine.goto(url('/dashboard'))
      assert.equal(
        new URL(mine.url()).pathname,
        '/dashboard',
        'the session that changed the password was ended too',
      )

      // ---- 🛑 the other one is sent to sign in again
      await theirs.goto(url('/dashboard'))
      await theirs.waitForLoadState('networkidle')
      assert.equal(
        new URL(theirs.url()).pathname,
        '/login',
        'the other session survived the password change',
      )

      // ---- and the new password is the one that works
      const fresh = await (await browser.newContext(contextOptions)).newPage()
      await signIn(fresh, person.email, person.password)
      assert.equal(new URL(fresh.url()).pathname, '/login', 'the old password still signs in')
      await signIn(fresh, person.email, changed)
      assert.equal(new URL(fresh.url()).pathname, '/dashboard', 'the new password does not sign in')

      assert.deepEqual(failures, [], 'a page threw during the change')
    } finally {
      await browser.close()
    }
  },
)
