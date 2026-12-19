// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
/*
 * An organisation and a project, from nothing to a page somebody can read, in
 * the dashboard alone (§17 P48's first exit criterion; D2 RM-319, D4 RM-321).
 *
 * The seeded person holds the installation's owner role, as the account
 * `docup:install` creates does, and the walk founds an organisation of its
 * own from Installation → Organisations before anything else: the
 * organisation the seed made is never used.
 *
 * tests/Feature/Projects/DashboardWalkTest.php proves each request of this
 * through the kernel. Only a browser proves the pages send those requests:
 * that the form in the side panel posts, that the chosen archive travels as a
 * file, that the menu's "make it the default" is one press, and that what the
 * server answered is what the page then shows. No terminal, no API token and
 * no address typed by hand after the list of projects.
 *
 * 🛑 The last step asks the edge for the page at the address the dashboard
 * showed. Under DOCUP_E2E=1 that is CI's real edge and the answer must be the
 * uploaded page. A development server has no edge to hand the file to (§8.9.8:
 * documentation bytes never pass through PHP), so there the handoff itself is
 * what is checked.
 *
 * Environment: see tests/Browser/dashboard-pages.mjs.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import { request as httpRequest } from 'node:http'
import { gzipSync } from 'node:zlib'
import { base, contextOptions, landed, launch, seedFixture, skip, url } from './dashboard-pages.mjs'

const required = process.env.DOCUP_E2E === '1'

/** A gzipped ustar archive of the given files: what a documentation build uploads. */
function archiveOf(files) {
    const blocks = []

    for (const [name, text] of Object.entries(files)) {
        const body = Buffer.from(text)
        const header = Buffer.alloc(512)
        const octal = (value, width) => `${value.toString(8).padStart(width - 1, '0')}\0`

        header.write(name, 0, 100)
        header.write(octal(0o644, 8), 100)
        header.write(octal(0, 8), 108)
        header.write(octal(0, 8), 116)
        header.write(octal(body.length, 12), 124)
        header.write(octal(Math.floor(Date.now() / 1000), 12), 136)
        // The checksum is taken with its own field read as eight spaces.
        header.write('        ', 148)
        header.write('0', 156)
        header.write('ustar\x0000', 257)
        header.write(`${header.reduce((sum, byte) => sum + byte, 0).toString(8).padStart(6, '0')}\0 `, 148)

        blocks.push(header, body, Buffer.alloc((512 - (body.length % 512)) % 512))
    }

    // Two empty blocks end an archive.
    blocks.push(Buffer.alloc(1024))

    return gzipSync(Buffer.concat(blocks))
}

/** A plain GET to the edge for `host`, as a reader's browser would make it. */
function readAt(host, path) {
    const edge = new URL(base)

    return new Promise((resolve, reject) => {
        const request = httpRequest({ hostname: edge.hostname, port: edge.port, path, headers: { Host: host, Accept: 'text/html' } }, (response) => {
            let body = ''
            response.setEncoding('utf8')
            response.on('data', (chunk) => { body += chunk })
            response.on('end', () => resolve({ status: response.statusCode, headers: response.headers, body }))
        })
        request.on('error', reject)
        request.end()
    })
}

test('an owner creates an organisation and a project, uploads a site, makes it public and reads it, in the dashboard alone', { skip, timeout: 180_000 }, async () => {
    const person = seedFixture()
    const browser = await launch()
    const slug = `walk-${randomBytes(4).toString('hex')}`
    const organisation = `walk-org-${randomBytes(4).toString('hex')}`
    const marker = `Hello from ${slug}`

    try {
        const page = await (await browser.newContext(contextOptions)).newPage()
        const failures = []
        page.on('pageerror', (error) => failures.push(String(error)))

        const org = `/o/${organisation}`
        const project = `${org}/projects/${slug}`
        const at = (path) => page.waitForURL((target) => target.pathname === path, { timeout: 30_000 })
        const row = page.locator('[data-version-row="latest"]')
        const panel = page.locator('[data-version-panel]')
        const choose = async (action) => {
            await row.locator('[data-version-actions]').click()
            await page.locator(`[data-version-menu] [data-action="${action}"]`).click()
        }

        await page.goto(url('/login'))
        await page.fill('#email', person.email)
        await page.fill('#password', person.password)
        await page.keyboard.press('Enter')
        // RM-329: signing in lands in an organisation, or on the list of them.
        await page.waitForURL((target) => landed(target.pathname), { timeout: 30_000 })

        // ---- the organisation, from the installation's page in the sidebar
        await page.locator('a[href$="/installation/organisations"]').first().click()
        await at('/installation/organisations')
        // RM-331: the form is in a dialog, opened from the page's header.
        await page.click('[data-organisation-create-open]')
        await page.fill('#name', 'Walked Organisation')
        await page.fill('#slug', organisation)
        await page.click('[data-organisation-create]')
        // Its founder is its administrator, so its own pages open.
        await at(org)

        // ---- the project, from the list's own button
        await page.goto(url(`${org}/projects`))
        await page.click('[data-new-project]')
        await at(`${org}/new-project`)

        await page.fill('#name', 'Walked Guide')
        await page.fill('#slug', slug)
        // 🛑 A version can be no more open than its project (§12): an
        // anonymous reader is refused a public version of a members' project.
        await page.click('#visibility-public')
        // The address is shown before the project exists.
        await page.locator('[data-testid="address"]').getByText(`https://${slug}.`).waitFor({ timeout: 30_000 })
        await page.click('[data-testid="submit"]')
        await at(project)

        // ---- a version, from the project's Versions tab
        await page.click(`a[href$="${project}/versions"]`)
        await at(`${project}/versions`)

        await page.click('[data-add-version]')
        await panel.locator('#version-slug').fill('latest')
        await panel.locator('[data-testid="add-version"] button[type="submit"]').click()
        await row.waitFor({ timeout: 30_000 })
        assert.equal(await row.locator('[data-version-state]').getAttribute('data-version-state'), 'empty')

        // ---- its site, uploaded as a file
        await row.locator('[data-version-upload]').click()
        await panel.locator('#archive').setInputFiles({
            name: 'site.tar.gz',
            mimeType: 'application/gzip',
            buffer: archiveOf({ 'html/index.html': `<!doctype html><html lang="en"><head><title>Walk</title></head><body><p>${marker}</p></body></html>` }),
        })
        await panel.locator('[data-testid="upload-build"] button[type="submit"]').click()
        await row.locator('[data-version-state="published"]').waitFor({ timeout: 60_000 })

        // ---- anyone may read it, and it is the version a reader lands on
        await choose('reading')
        await panel.locator('#reading-public').click()
        await panel.locator('[data-testid="version-reading"] button[type="submit"]').click()
        await panel.waitFor({ state: 'detached', timeout: 30_000 })

        await choose('default')
        await row.locator('[data-version-default]').waitFor({ timeout: 30_000 })

        // 🛑 Focus is back on the row's menu after the action, not lost to the
        // top of the page (WCAG 2.4.3).
        assert.equal(
            await page.evaluate(() => document.activeElement?.hasAttribute('data-version-actions') ?? false),
            true,
            'focus did not return to the version’s menu',
        )

        // ---- read it at the address the dashboard shows
        const address = new URL(await row.locator('[data-version-read]').getAttribute('href'))
        assert.equal(address.pathname, '/en/latest/')
        assert.equal(address.hostname.startsWith(`${slug}.`), true, `${address.hostname} is not the project's own address`)

        const read = await readAt(address.host, address.pathname)
        assert.equal(read.status, 200, `the page at ${address.href} answered ${read.status}`)

        if (required) {
            assert.ok(read.body.includes(marker), 'the edge did not serve the uploaded page')
        } else {
            assert.ok(read.body.includes(marker) || read.headers['x-accel-redirect'], 'the page was neither served nor handed to an edge')
        }

        // ---- the build that upload made, and its own page
        await page.click(`a[href$="${project}/builds"]`)
        await at(`${project}/builds`)
        assert.equal(await page.locator('[data-build-row]').count(), 1)
        await page.locator('[data-build-row] a').first().click()
        await page.locator('[data-build-id]').waitFor({ timeout: 30_000 })
        assert.equal(await page.locator('[data-build-state]').first().getAttribute('data-build-state'), 'published')

        // ---- and the address it is served at, live
        await page.click(`a[href$="${project}/domains"]`)
        await at(`${project}/domains`)
        const own = page.locator(`[data-address-row="${address.hostname}"]`)
        await own.waitFor({ timeout: 30_000 })
        assert.equal(await own.locator('[data-address-state]').getAttribute('data-address-state'), 'active')

        assert.deepEqual(failures, [], 'a page threw while the walk was made')
    } finally {
        await browser.close()
    }
})
