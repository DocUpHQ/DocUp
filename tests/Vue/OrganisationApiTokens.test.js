// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { forms, messages, pageFlash, resetInertia, router } from './inertia-stub.js'
import { alertDialog, kitEnvironment, mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: ApiTokens } = await import('../../resources/js/Pages/Organisations/ApiTokens.vue')

const t = messages({
  states: { active: 'Active', rotated: 'Replaced', revoked: 'Revoked', expired: 'Expired' },
  copy_now: 'Copy the secret for “:name” now.',
  revoke_named: 'Revoke :name',
  revoke_question: 'Revoke “:name”?',
  rotate_named: 'Replace :name with a new secret',
  rotate_question: 'Replace “:name”?',
  everywhere: 'Whole organisation',
})

const BASE = '/o/acme/tokens'

const active = {
  id: 't-1',
  name: 'release',
  project: 'Guide',
  capabilities: ['project.version.publish'],
  state: 'active',
  expires_at: '2027-03-01T00:00:00Z',
  last_used_at: null,
  created_at: '2026-12-01T00:00:00Z',
}

const revoked = { ...active, id: 't-2', name: 'old', project: null, state: 'revoked' }

/*
 * RM-320 (§17 P48 D3, §8.13.6). A person's own tokens: the secret shown once
 * and in full, the choices limited to what they may do, and revoking and
 * replacing asking first, by name.
 */
describe('Organisations/ApiTokens', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const render = (overrides = {}) =>
    mount(ApiTokens, {
      organisation: { slug: 'acme', name: 'Acme' },
      tokens: [active, revoked],
      capabilities: [
        { id: 'project.view', description: 'View a project.' },
        { id: 'project.version.publish', description: 'Publish.' },
      ],
      projects: [{ id: 'p-1', name: 'Guide' }],
      latest: '2027-12-18',
      may: { revoke: true },
      t,
      ...overrides,
    })

  const row = (name) => view.el.querySelector(`[data-token="${name}"]`)

  it('lists each token with where it works and its state in a word', async () => {
    view = await render()

    expect(row('release').textContent).toContain('Guide')
    expect(row('release').textContent).toContain('project.version.publish')
    expect(row('release').textContent).toContain('Active')
    expect(row('old').textContent).toContain('Whole organisation')
    expect(row('old').textContent).toContain('Revoked')
  })

  /*
   * RM-785 (B39-8): the day chosen, east of UTC too. The server stores 30 June
   * as its last second in UTC, which is 1 July in British Summer Time.
   */
  it('lists an expiry as the day that was chosen, east of UTC', async () => {
    const zone = process.env.TZ
    process.env.TZ = 'Europe/London'

    try {
      // The zone took effect: read locally, that instant is already 1 July.
      expect(new Date('2027-06-30T23:59:59Z').getDate()).toBe(1)

      view = await render({ tokens: [{ ...active, expires_at: '2027-06-30T23:59:59.000000Z' }] })

      const chosen = new Date(Date.UTC(2027, 5, 30, 12)).toLocaleDateString(undefined, {
        timeZone: 'UTC',
      })
      const nextDay = new Date(Date.UTC(2027, 6, 1, 12)).toLocaleDateString(undefined, {
        timeZone: 'UTC',
      })
      expect(row('release').textContent).toContain(chosen)
      expect(row('release').textContent).not.toContain(nextDay)
    } finally {
      process.env.TZ = zone
    }
  })

  it('offers to revoke or replace only a working token, and asks first, by name', async () => {
    view = await render()

    expect(row('old').querySelector('[data-token-revoke]')).toBeNull()
    expect(row('old').querySelector('[data-token-rotate]')).toBeNull()

    const revoke = row('release').querySelector('[data-token-revoke]')
    expect(revoke.getAttribute('aria-label')).toBe('Revoke release')

    revoke.click()
    await settle()

    expect(alertDialog().textContent).toContain('Revoke “release”?')
    expect(router.delete).not.toHaveBeenCalled()

    expect(router.delete).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()

    expect(router.delete).toHaveBeenCalledWith(`${BASE}/t-1`, expect.any(Object))
  })

  it('offers to revoke a replaced token, whose secret still works, and not to replace it again', async () => {
    view = await render({ tokens: [{ ...active, id: 't-3', name: 'replaced', state: 'rotated' }] })

    expect(row('replaced').querySelector('[data-token-revoke]')).not.toBeNull()
    expect(row('replaced').querySelector('[data-token-rotate]')).toBeNull()
  })

  it('replaces a token after asking', async () => {
    view = await render()

    row('release').querySelector('[data-token-rotate]').click()
    await settle()
    expect(router.post).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()

    expect(router.post).toHaveBeenCalledWith(`${BASE}/t-1/rotate`, {}, expect.any(Object))
  })

  it('offers no revoke to somebody who may not revoke', async () => {
    view = await render({ may: { revoke: false } })

    expect(view.el.querySelector('[data-token-revoke]')).toBeNull()
    expect(row('release').querySelector('[data-token-rotate]')).not.toBeNull()
  })

  it('shows a new secret once, in full, with a way to copy it', async () => {
    // Joined at run time so no commit carries a credential-shaped string (.gitleaks.toml).
    const secret = ['docup', 'pat', 'abcdef0123456789'].join('_')
    const writeText = vi.fn(() => Promise.resolve())
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })

    pageFlash.issued = { name: 'release', secret }
    view = await render()

    const notice = view.el.querySelector('[data-testid="issued-token"]')
    expect(notice.textContent).toContain('Copy the secret for “release” now.')
    expect(notice.querySelector('code').textContent).toBe(secret)

    notice.querySelector('[data-token-copy]').click()
    await settle()

    expect(writeText).toHaveBeenCalledWith(secret)
    expect(notice.querySelector('[role="status"]').textContent).toBe('[copied]')
  })

  it('creates a token with the chosen capabilities, project and day', async () => {
    view = await render()
    const form = forms[0]

    const box = view.el.querySelector('[data-capability="project.view"]')
    box.click()
    await settle()
    expect(form.capabilities).toEqual(['project.view'])

    box.click()
    await settle()
    expect(form.capabilities).toEqual([])

    view.el.querySelector('[data-capability="project.version.publish"]').click()
    await settle()

    expect(view.el.querySelector('#token-expires').getAttribute('max')).toBe('2027-12-18')
    expect(view.el.querySelector('#token-project').textContent).toContain('Guide')

    view.el.querySelector('[data-testid="token-form"]').dispatchEvent(new Event('submit'))
    expect(form.post).toHaveBeenCalledWith(BASE, expect.any(Object))
    expect(form.capabilities).toEqual(['project.version.publish'])
  })

  it('shows a refusal from the server as an alert', async () => {
    view = await render({
      errors: { token: 'A token cannot do more than you can. (token.exceeds_minter)' },
    })

    const refusal = view.el.querySelector('[data-testid="tokens-refusal"]')
    expect(refusal.getAttribute('role')).toBe('alert')
    expect(refusal.textContent).toContain('token.exceeds_minter')
  })

  // RM-785 (B39-11): the create form's refusal is in the form, not at the top of the page.
  it("shows the create form's refusal in the form", async () => {
    const refusal = 'A token cannot do more than you can. (token.exceeds_minter)'
    view = await render({ errors: { token: refusal } })
    forms[0].errors.token = refusal
    await settle()

    const form = view.el.querySelector('[data-testid="token-form"]')
    expect(form.querySelector('[data-testid="create-refusal"]').textContent).toContain(
      'token.exceeds_minter',
    )
    expect(view.el.querySelector('[data-testid="tokens-refusal"]')).toBeNull()
  })

  it('says so when there are no tokens', async () => {
    view = await render({ tokens: [] })

    expect(view.el.textContent).toContain('[empty]')
    expect(view.el.querySelector('table')).toBeNull()
  })
})
