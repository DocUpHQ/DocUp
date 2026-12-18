// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount } from './mount.js'

vi.mock('@inertiajs/vue3', () => ({
  Head: { render: () => null },
  Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
  useForm: () => ({ processing: false, post: vi.fn() }),
}))

const { default: Home } = await import('../../resources/js/Pages/Dashboard/Home.vue')

/* Each message answers with its own key, so a test sees which one the page chose. */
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
 * RM-316: with no organisation, the installation owner is told how to create
 * the first one. Everybody else is still told to wait for an invitation.
 */
describe('Dashboard home, with no organisation', () => {
  let page

  afterEach(() => page?.unmount())

  it('tells the owner how to create the first organisation', async () => {
    page = await mount(Home, { organisations: [], can_create_organisation: true, t })

    expect(page.el.textContent).toContain('[empty_owner]')
    expect(page.el.querySelector('pre code')?.textContent).toBe('[empty_owner_command]')
    expect(page.el.textContent).not.toContain('[empty]')
  })

  it('tells anybody else an administrator can invite them', async () => {
    page = await mount(Home, { organisations: [], can_create_organisation: false, t })

    expect(page.el.textContent).toContain('[empty]')
    expect(page.el.textContent).not.toContain('[empty_owner]')
  })
})
