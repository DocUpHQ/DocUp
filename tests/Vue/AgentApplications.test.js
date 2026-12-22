// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { reactive } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, settle } from './mount.js'

const router = { put: vi.fn(), delete: vi.fn() }
const forms = []
vi.mock('@inertiajs/vue3', () => ({
  router: {
    put: (...args) => router.put(...args),
    delete: (...args) => router.delete(...args),
  },
  useForm: (data) => {
    const form = reactive({
      ...data,
      errors: {},
      processing: false,
      put: vi.fn(),
      post: vi.fn(),
      reset: vi.fn(),
    })
    forms.push(form)

    return form
  },
}))

const { default: AgentApplications } =
  await import('../../resources/js/Components/AgentApplications.vue')

const named = {
  policies: {},
  states: { pending: 'Waiting', approved: 'Approved', refused: 'Refused' },
  statuses: {},
}
const t = new Proxy(named, {
  get: (known, key) =>
    known[key] ??
    (String(key).endsWith('_question') ? `${String(key)} :name :host` : `[${String(key)}]`),
})
const approval = (state) => ({
  id: `id-${state}`,
  client_id: `https://${state}.example.com/client.json`,
  host: `${state}.example.com`,
  name: `Agent ${state}`,
  state,
  requested_at: '2026-12-21 09:00:00.000',
})

/*
 * SPEC 8.24.11 and 8.24.13 (RM-362). The page sends decisions and makes
 * none: each goes to its own address, after a question naming the host.
 */
describe('AgentApplications', () => {
  let page

  beforeEach(() => {
    router.put.mockClear()
    router.delete.mockClear()
    forms.length = 0
  })
  afterEach(() => page?.unmount())

  const render = async (props = {}) => {
    page = await mount(AgentApplications, {
      base: '/o/acme/agents',
      policy: { client_policy: 'approved', grant_days: 30, grant_days_max: 90 },
      identityProvider: { binding_id: null, active: false, choices: [] },
      approvals: ['pending', 'approved', 'refused'].map(approval),
      clients: [],
      connections: [],
      t,
      ...props,
    })
    await settle()

    return page.el
  }

  const confirm = async (trigger) => {
    trigger.click()
    await settle()
    const dialog = document.querySelector('[role="alertdialog"]')
    const text = dialog.textContent
    ;[...dialog.querySelectorAll('button')].at(-1).click()
    await settle()

    return text
  }

  it('offers approval and refusal only where they would change something', async () => {
    const el = await render()
    const buttons = (state) =>
      [
        ...el.querySelectorAll(`[data-approval="https://${state}.example.com/client.json"] button`),
      ].map((button) => button.textContent.trim())

    expect(buttons('pending')).toEqual(['[approve]', '[refuse]'])
    expect(buttons('approved')).toEqual(['[refuse]'])
    expect(buttons('refused')).toEqual(['[approve]'])
  })

  it('asks about the host, not only the name, before it approves', async () => {
    const el = await render()
    const question = await confirm(
      el.querySelector('[data-approval="https://pending.example.com/client.json"] button'),
    )

    expect(question).toContain('Agent pending pending.example.com')
    expect(router.put).toHaveBeenCalledWith(
      '/o/acme/agents/approvals/id-pending',
      { decision: 'approve' },
      { preserveScroll: true },
    )
  })

  it('disconnects one connection at its own address', async () => {
    const el = await render({
      connections: [
        {
          id: 'c1',
          client: 'Example Agent',
          host: 'agent.example.com',
          reader: '3f2a91bc',
          binding: 'Acme SSO',
          granted_at: '2026-12-21 09:00:00.000',
          last_used_at: null,
          expires_at: '2027-01-20 09:00:00.000',
        },
      ],
    })

    expect(el.querySelector('[data-connection="c1"]').textContent).toContain('3f2a91bc')
    await confirm(el.querySelector('[data-connection="c1"] button'))
    expect(router.delete).toHaveBeenCalledWith('/o/acme/agents/connections/c1', {
      preserveScroll: true,
    })
  })

  it('says that a connection the identity provider made can come back', async () => {
    const el = await render({
      connections: [
        {
          id: 'c2',
          client: 'Example Agent',
          host: 'agent.example.com',
          reader: '3f2a91bc',
          binding: 'Acme SSO',
          agreed_by: 'identity_provider',
          granted_at: '2026-12-21 09:00:00.000',
          last_used_at: null,
          expires_at: '2026-12-21 10:00:00.000',
        },
      ],
    })

    expect(el.querySelector('[data-connection="c2"]').textContent).toContain('[by_provider]')
    expect(await confirm(el.querySelector('[data-connection="c2"] button'))).toContain(
      'disconnect_provider_question',
    )
  })

  it('shows a secret only when the server has just sent one', async () => {
    let el = await render({ registered: { name: 'Bot', client_id: 'docup_app_1', secret: 'once' } })
    expect(el.querySelector('[data-testid="registered-client"]').textContent).toContain('once')
    page.unmount()

    el = await render()
    expect(el.querySelector('[data-testid="registered-client"]')).toBeNull()
  })
})
