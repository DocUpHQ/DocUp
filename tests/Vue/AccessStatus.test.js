// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, reactive } from 'vue'
import { mount } from './mount.js'

vi.mock('@inertiajs/vue3', () => ({
  Head: defineComponent({ render: () => null }),
  router: { patch: vi.fn(), post: vi.fn(), delete: vi.fn() },
  usePage: () => ({ props: { errors: {} } }),
  useForm: (fields) =>
    reactive({ ...fields, errors: {}, processing: false, post: vi.fn(), reset: vi.fn() }),
}))

const { default: Access } = await import('../../resources/js/Pages/Projects/Access.vue')

/*
 * §9.5.2 (RM-71): the access controllers flash a status as a code, such as
 * `binding-created`. The reader is shown the code's message in their locale,
 * never the code. A code with no message, such as one typed into the query
 * string, is shown as itself, as text.
 */
describe('Access page: status messages', () => {
  let page

  afterEach(() => page?.unmount())

  const t = new Proxy(
    {
      title: 'Access — :project',
      statuses: { 'binding-created': 'Binding created. It starts as a draft.' },
    },
    {
      get: (messages, key) =>
        typeof key !== 'string' || key.startsWith('__v') || key === 'then' || key === 'toJSON'
          ? undefined
          : (messages[key] ?? `[${key}]`),
      has: () => true,
    },
  )

  const props = (status) => ({
    t,
    status,
    organisation: { slug: 'acme' },
    project: { slug: 'guide', name: 'Guide', visibility: 'private' },
    bindings: [],
    policy: null,
    requirementChoices: [],
    shareLinks: [],
  })

  const banner = () => page.el.querySelector('[data-testid="access-status"]')

  it('shows the message for a status code, not the code', async () => {
    page = await mount(Access, props('binding-created'))

    expect(banner().textContent.trim()).toBe('Binding created. It starts as a draft.')
  })

  it('shows an unknown code as itself, escaped', async () => {
    page = await mount(Access, props('<b>not-a-code</b>'))

    expect(banner().textContent.trim()).toBe('<b>not-a-code</b>')
    expect(banner().querySelector('b')).toBeNull()
  })

  it('shows no banner without a status', async () => {
    page = await mount(Access, props(null))

    expect(banner()).toBeNull()
  })
})
