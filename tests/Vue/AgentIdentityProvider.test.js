// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { reactive } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, settle } from './mount.js'

const put = vi.fn()
let errors = {}
vi.mock('@inertiajs/vue3', () => ({
  useForm: (data) => {
    let shape = (values) => values
    const form = reactive({
      ...data,
      errors,
      processing: false,
      transform: (callback) => {
        shape = callback

        return form
      },
      put: (url) => put(url, shape({ binding_id: form.binding_id })),
    })

    return form
  },
}))

const { default: AgentIdentityProvider } =
  await import('../../resources/js/Components/AgentIdentityProvider.vue')

const t = new Proxy({}, { get: (_, key) => `[${String(key)}]` })
const acme = { id: 'b1', name: 'Acme SSO', issuer: 'https://login.acme.example' }
const other = { id: 'b2', name: 'Other SSO', issuer: null }

/* SPEC 8.24.12 (RM-363). */
describe('AgentIdentityProvider', () => {
  let page

  beforeEach(() => {
    put.mockClear()
    errors = {}
  })
  afterEach(() => page?.unmount())

  const render = async (provider) => {
    page = await mount(AgentIdentityProvider, {
      base: '/o/acme/agents',
      provider: {
        binding_id: null,
        active: false,
        choices: [acme, other],
        audience: 'https://docup.example.test',
        resource: 'https://docup.example.test/mcp/acme',
        scope: 'docs:read',
        ...provider,
      },
      t,
    })
    await settle()

    return page.el
  }

  const choose = async (el, value) => {
    const select = el.querySelector('select')
    select.value = value
    select.dispatchEvent(new Event('change', { bubbles: true }))
    await settle()
  }
  const saveButton = (el) => [...el.querySelectorAll('button')].at(-1)

  it('says what is needed when there is no provider to choose', async () => {
    const el = await render({ choices: [] })

    expect(el.querySelector('[data-testid="idp-empty"]')).not.toBeNull()
    expect(el.querySelector('form')).toBeNull()
  })

  it('names each provider with its issuer, and saves the first choice without a question', async () => {
    const el = await render()
    expect(el.textContent).toContain('Acme SSO (https://login.acme.example)')
    expect(saveButton(el).disabled).toBe(true)
    expect(el.querySelector('[data-testid="idp-details"]')).toBeNull()

    await choose(el, 'b1')
    el.querySelector('form').dispatchEvent(new Event('submit', { cancelable: true }))
    expect(put).toHaveBeenCalledWith('/o/acme/agents/identity-provider', { binding_id: 'b1' })
  })

  it('asks before it changes one that is set, and sends null for none', async () => {
    const el = await render({ binding_id: 'b1', active: true })
    expect(el.querySelector('[data-testid="idp-details"]').textContent).toContain(
      'https://docup.example.test/mcp/acme',
    )

    await choose(el, '')
    saveButton(el).click()
    await settle()
    expect(put).not.toHaveBeenCalled()

    const dialog = document.querySelector('[role="alertdialog"]')
    expect(dialog.textContent).toContain('[idp_change_question]')
    ;[...dialog.querySelectorAll('button')].at(-1).click()
    await settle()
    expect(put).toHaveBeenCalledWith('/o/acme/agents/identity-provider', { binding_id: null })
  })

  it('warns that a provider that is no longer active connects nobody', async () => {
    const el = await render({ binding_id: 'gone', active: false })

    expect(el.querySelector('[data-testid="idp-inactive"]')).not.toBeNull()
    expect(el.querySelector('select').value).toBe('gone')
  })

  it('shows why a choice was refused', async () => {
    errors = { binding_id: 'Choose an active provider.' }
    const el = await render()

    expect(el.querySelector('[role="alert"]').textContent).toContain('Choose an active provider.')
  })
})
