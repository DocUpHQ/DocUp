// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { messages, pageErrors, resetInertia, router } from './inertia-stub.js'
import { kitEnvironment, mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: AuditLog } = await import('../../resources/js/Pages/Organisations/AuditLog.vue')

const t = messages({
  actor_types: { user: 'A person', system: 'DocUp' },
  someone: 'A person no longer here',
  details: 'Details of event :sequence',
})

const BASE = '/o/acme/audit'

const minted = {
  sequence: 7,
  occurred_at: '2026-12-18 10:00:00.000',
  actor_type: 'user',
  actor: 'Ada',
  action: 'token.minted',
  subject_type: 'api_token',
  reason_code: null,
  payload: '{\n    "capabilities": ["project.view"]\n}',
}

const created = {
  ...minted,
  sequence: 6,
  actor_type: 'system',
  actor: null,
  action: 'project.created',
  payload: null,
}
const gone = { ...minted, sequence: 5, actor: null }

/*
 * RM-320 (§17 P48 D3, §8.22.5). The organisation's audit log: who did what,
 * the detail on request, the filters in the address, and the older pages.
 */
describe('Organisations/AuditLog', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const render = (overrides = {}) =>
    mount(AuditLog, {
      organisation: { slug: 'acme', name: 'Acme' },
      events: [minted, created, gone],
      filters: { from: '', to: '', action: '' },
      older: null,
      t,
      ...overrides,
    })

  const row = (sequence) => view.el.querySelector(`[data-audit-event="${sequence}"]`)

  it('says who did each thing, in words', async () => {
    view = await render()

    expect(row(7).textContent).toContain('Ada')
    expect(row(6).textContent).toContain('DocUp')
    expect(row(5).textContent).toContain('A person no longer here')
    expect(row(7).querySelector('th code').textContent).toBe('token.minted')
  })

  it('shows an event’s detail on request, in full', async () => {
    view = await render()

    const details = row(7).querySelector('details')
    expect(details.querySelector('summary').textContent.trim()).toBe('Details of event 7')
    expect(details.querySelector('pre').textContent).toContain('"project.view"')
    expect(row(6).querySelector('details')).toBeNull()
  })

  it('puts only the filters that are filled in into the address', async () => {
    view = await render()

    const action = view.el.querySelector('input[name="action"]')
    action.value = 'token'
    action.dispatchEvent(new Event('input'))
    await settle()

    view.el.querySelector('[data-testid="audit-filters"]').dispatchEvent(new Event('submit'))

    expect(router.get).toHaveBeenCalledWith(BASE, { action: 'token' }, expect.any(Object))
  })

  // RM-785 (B39-10): a refused filter is named at its field, and what was typed stays.
  it('names a refused filter at its field and keeps what was typed', async () => {
    pageErrors.action = 'The action may hold only lower-case letters, digits, dots and underscores.'
    view = await render()

    const action = view.el.querySelector('input[name="action"]')
    action.value = 'token*'
    action.dispatchEvent(new Event('input'))
    await settle()
    view.el.querySelector('[data-testid="audit-filters"]').dispatchEvent(new Event('submit'))

    expect(router.get.mock.calls[0][2]).toMatchObject({ preserveState: 'errors' })
    expect(view.el.textContent).toContain('The action may hold only lower-case letters')
    expect(action.value).toBe('token*')
  })

  it('offers older events, keeping the filters, and the way back', async () => {
    view = await render({ filters: { from: '', to: '', action: 'token' }, older: 5, paged: true })

    expect(view.el.querySelector('[data-audit-older]').getAttribute('href')).toBe(
      `${BASE}?action=token&before=5`,
    )
    expect(view.el.querySelector('[data-audit-newest]').getAttribute('href')).toBe(
      `${BASE}?action=token`,
    )
  })

  it('offers no paging on the only page', async () => {
    view = await render()

    expect(view.el.querySelector('[data-audit-older]')).toBeNull()
    expect(view.el.querySelector('[data-audit-newest]')).toBeNull()
  })

  it('says so when nothing matches', async () => {
    view = await render({ events: [] })

    expect(view.el.querySelector('[role="status"]').textContent).toContain('[empty]')
    expect(view.el.querySelector('table')).toBeNull()
  })
})
