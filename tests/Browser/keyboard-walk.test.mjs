// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
/*
 * An operator sets up reader access without a mouse (WCAG 2.1.1, RM-74).
 *
 * dashboard-keyboard-layout.test.mjs shows that Tab reaches every control on
 * every page. This shows that a whole task can be finished that way: sign in,
 * find the project, create an OIDC binding and a share-link binding, write the
 * policy, issue a link and revoke it. The reader's half, also by keyboard
 * alone, is password-reader.test.mjs.
 *
 * 🛑 No `click`, `fill` or `selectOption` here: each acts on an element the
 * keyboard might never reach, so one of them would hide the very failure.
 * The binding's test login needs an identity provider and is not walked.
 *
 * Environment: see tests/Browser/dashboard-pages.mjs.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { contextOptions, launch, seedFixture, skip, tabTo, url } from './dashboard-pages.mjs'

test('an operator signs in, sets up reader access and revokes a link with the keyboard alone', { skip, timeout: 180_000 }, async () => {
    const person = seedFixture()
    const browser = await launch()

    try {
        const page = await (await browser.newContext(contextOptions)).newPage()
        const write = async (selector, text) => {
            await tabTo(page, selector)
            await page.keyboard.type(text)
        }
        const press = async (selector, key = 'Enter') => {
            await tabTo(page, selector)
            await page.keyboard.press(key)
        }
        const follow = async (path) => {
            await press(`a[href$="${path}"]`)
            await page.waitForURL((target) => target.pathname === path, { timeout: 30_000 })
        }
        const shows = (text, within = 'main') => page.locator(within).getByText(text).first().waitFor({ timeout: 30_000 })

        await page.goto(url('/login'))
        await write('#email', person.email)
        await write('#password', person.password)
        await page.keyboard.press('Enter')
        await page.waitForURL((target) => target.pathname === '/dashboard', { timeout: 30_000 })

        // RM-323: an organisation's row opens its overview, and the sidebar
        // there leads to its projects.
        const projects = `/o/${person.organisation.slug}/projects`
        await follow(`/o/${person.organisation.slug}`)
        await follow(projects)
        await follow(`${projects}/${person.project.slug}`)
        await follow(`${projects}/${person.project.slug}/access`)

        const binding = '[data-testid=binding-form]'
        await write(`${binding} [name=name]`, 'Staff sign-in')
        await write(`${binding} [name=issuer]`, 'https://identity.example.com')
        await write(`${binding} [name=client_id]`, 'docup')
        await write(`${binding} [name=client_secret]`, 'not-a-secret')
        await page.keyboard.press('Enter')
        await shows('Staff sign-in', 'table')

        await press(`${binding} [name=type]`, 'ArrowDown')
        await write(`${binding} [name=name]`, 'Links')
        // The kit's checkbox is a button with the checkbox role (RM-323).
        await press(`${binding} #binding-shareable`, 'Space')
        await press(`${binding} [type=submit]`)
        await page.locator('[data-testid=share-form]').waitFor({ timeout: 30_000 })

        await press('[data-testid=create-policy]')
        await write('[data-testid=rule-form] [name=label]', 'Anyone with a link')
        await page.keyboard.press('Enter')
        await page.locator('[data-rule="Anyone with a link"]').waitFor({ timeout: 30_000 })

        await press('[data-testid=share-form] [name=binding_id]', 'ArrowDown')
        await write('[data-testid=share-form] [name=label]', 'For a reviewer')

        // A link must expire (§8.12.16). The date is typed part by part, and a
        // machine's own settings decide whether the day or the month is first:
        // the 1st of January, the 2nd of February and so on read the same.
        const now = new Date()
        const next = new Date(now.getFullYear(), now.getMonth() + 1, 1)
        const part = String(next.getMonth() + 1).padStart(2, '0')
        await write('[data-testid=share-form] [name=expires_at]', `${part}${part}${next.getFullYear()}`)
        await page.keyboard.press('ArrowRight')
        await page.keyboard.type('1159PM')
        await press('[data-testid=share-form] [type=submit]')
        await page.locator('[data-testid=issued-secret]').waitFor({ timeout: 30_000 })

        // The question holds the focus, and its first answer is Cancel.
        const revoke = '[data-testid="revoke-For a reviewer"]'
        await press(revoke)
        // The open one: the session warning is an alert dialog too, and is
        // in every page, closed.
        await press('[role=alertdialog][data-state=open] button')
        // The kit's dialog hands the focus back once it has left the page,
        // a moment after the key press, so the test waits for it and does
        // not look at once. Without the focus the Enter below opens nothing.
        await page.waitForFunction((selector) => document.querySelector(selector) === document.activeElement, revoke, { timeout: 5_000 })
            .catch(() => assert.fail('Cancel gives the focus back'))
        await page.keyboard.press('Enter')
        await press('[role=alertdialog][data-state=open] [data-testid=confirm]')
        await page.locator('[data-share="For a reviewer"]').getByText('Revoked', { exact: false }).waitFor({ timeout: 30_000 })
    } finally {
        await browser.close()
    }
})
