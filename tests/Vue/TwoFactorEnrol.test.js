// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', () => ({
  Head: { render: () => null },
  router: { visit: vi.fn() },
}))

const { router } = await import('@inertiajs/vue3')
const { default: TwoFactorEnrol } = await import('../../resources/js/Pages/Auth/TwoFactorEnrol.vue')

/*
 * The page's copy arrives as `t`, from lang/<locale>/auth.php (§9.5.2, RM-71).
 * Each key answers with its own name in brackets, so a test can see which
 * message the page chose without restating the English. Vue's internal probes
 * answer undefined, so the object is not mistaken for a ref.
 */
const t = new Proxy(
  {},
  {
    get: (_, key) =>
      typeof key === 'string' && !key.startsWith('__v') && key !== 'then' && key !== 'toJSON'
        ? `[${key}]`
        : undefined,
    has: () => true,
  },
)

/*
 * SPEC 8.13.4's enrolment page (RM-163 Q-16). The page posts to Fortify and
 * computes no secret itself; these tests hold it to the three things it does
 * decide: saying why enrolment is required, not offering enrolment twice, and
 * showing Fortify's own error message rather than a paraphrase.
 */
describe('TwoFactorEnrol', () => {
  let page

  afterEach(() => {
    page?.unmount()
    vi.unstubAllGlobals()
  })

  it('names the roles that oblige enrolment', async () => {
    page = await mount(TwoFactorEnrol, { required: true, because: ['org_admin'], t })

    expect(page.el.textContent).toContain('org_admin')
    expect(page.el.textContent).toContain('[blocked_until_done]')
    expect(page.el.textContent).toContain('[required_organisation]')
    expect(page.el.textContent).not.toContain('[required_installation]')
  })

  it('says when the whole installation requires it', async () => {
    page = await mount(TwoFactorEnrol, { required: true, installationWide: true, t })

    expect(page.el.textContent).toContain('[an_administrative_role]')
    expect(page.el.textContent).toContain('[required_installation]')
    expect(page.el.textContent).not.toContain('[required_organisation]')
  })

  it('does not offer to enrol an account that already has', async () => {
    page = await mount(TwoFactorEnrol, { enrolled: true, t })

    expect(page.el.querySelector('[data-testid="already-enrolled"]')).not.toBeNull()
    expect(page.el.querySelector('[data-testid="begin"]')).toBeNull()
  })

  it('shows the code to scan once Fortify issues a secret', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url) => {
        if (url === '/user/two-factor-qr-code') return json({ svg: '<svg data-testid="qr"></svg>' })
        if (url === '/user/two-factor-secret-key') return json({ secretKey: 'JBSWY3DPEHPK3PXP' })
        return json({})
      }),
    )

    page = await mount(TwoFactorEnrol, { t })
    page.el.querySelector('[data-testid="begin"]').click()
    await settle()

    expect(page.el.querySelector('[data-testid="qr"]')).not.toBeNull()
    expect(page.el.textContent).toContain('JBSWY3DPEHPK3PXP')
  })

  it("shows Fortify's own message when a step fails", async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => json({ message: 'Too many attempts.' }, 429)),
    )

    page = await mount(TwoFactorEnrol, { t })
    page.el.querySelector('[data-testid="begin"]').click()
    await settle()

    expect(page.el.textContent).toContain('Too many attempts.')
  })

  it('goes to confirm the password when the server asks for it (RM-474)', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => json({ message: 'Password confirmation required.' }, 423)),
    )

    page = await mount(TwoFactorEnrol, { t })
    page.el.querySelector('[data-testid="begin"]').click()
    await settle()

    expect(router.visit).toHaveBeenCalledWith('/account/two-factor')
  })

  it('turns the second step on only once it holds the recovery codes', async () => {
    const asked = []
    let codes = json({ message: 'Server Error' }, 500)
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url) => {
        asked.push(url)
        if (url === '/user/two-factor-qr-code') return json({ svg: '<svg></svg>' })
        if (url === '/user/two-factor-secret-key') return json({ secretKey: 'JBSWY3DPEHPK3PXP' })
        if (url === '/user/two-factor-recovery-codes') return codes
        return json({})
      }),
    )

    page = await mount(TwoFactorEnrol, { t })
    page.el.querySelector('[data-testid="begin"]').click()
    await settle()

    const input = page.el.querySelector('input[name="code"]')
    input.value = '123456'
    input.dispatchEvent(new Event('input'))
    await settle()
    page.el.querySelector('[data-testid="confirm"]').click()
    await settle()

    expect(page.el.textContent).toContain('Server Error')
    expect(asked).not.toContain('/user/confirmed-two-factor-authentication')

    codes = json(['aaaa-bbbb'])
    page.el.querySelector('[data-testid="confirm"]').click()
    await settle()

    expect(asked).toContain('/user/confirmed-two-factor-authentication')
    expect(page.el.querySelector('[data-testid="recovery-codes"]').textContent).toContain(
      'aaaa-bbbb',
    )
  })
})

function json(body, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}
