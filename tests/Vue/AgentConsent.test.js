// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null } }))

const { default: AgentConsent } = await import('../../resources/js/Pages/OAuth/AgentConsent.vue')
const { default: AgentAwaitingApproval } =
  await import('../../resources/js/Pages/OAuth/AgentAwaitingApproval.vue')

const consent = {
  title: 'Allow this AI application?',
  intro: ':client wants to read :organisation documentation for you.',
  client: 'Application',
  host: 'Its address',
  registered: 'Registered by your organisation',
  redirect: 'Your answer goes to',
  redirect_device: 'An application on this device (:host)',
  organisation: 'Organisation',
  reads: 'What it can do',
  reads_value: 'Search and read the documentation you can read.',
  lasts: 'For how long',
  days: 'Up to :count days',
  hours: 'Up to :count hours',
  sent_title: 'What it reads leaves DocUp',
  sent: 'Sent to the service that runs :client. Trust :host?',
  sent_registered: 'Sent to the service that runs :client.',
  allow: 'Allow',
  refuse: 'Do not allow',
}

/*
 * SPEC 8.24.11's consent screen (RM-362): "MUST name the client, the host of
 * its identifier URL, the organisation, what the client may read and for how
 * long, and that what it reads is sent to the client's own service."
 */
describe('AgentConsent', () => {
  let page

  afterEach(() => page?.unmount())

  const render = async (props = {}) => {
    page = await mount(AgentConsent, {
      client: 'Example Agent',
      host: 'agent.example.com',
      redirectHost: 'callback.example.net',
      organisation: 'Acme',
      lasts: { unit: 'days', count: 30 },
      csrfToken: 'the-token',
      t: consent,
      ...props,
    })
    await settle()

    return page.el
  }

  const fact = (el, key) => el.querySelector(`[data-fact="${key}"] dd`).textContent.trim()

  it('names everything the reader must know before agreeing', async () => {
    const el = await render()

    expect(fact(el, 'client')).toBe('Example Agent')
    expect(fact(el, 'host')).toBe('agent.example.com')
    expect(fact(el, 'redirect')).toBe('callback.example.net')
    expect(fact(el, 'organisation')).toBe('Acme')
    expect(fact(el, 'reads')).toBe('Search and read the documentation you can read.')
    expect(fact(el, 'lasts')).toBe('Up to 30 days')
    expect(el.querySelector('[data-testid="consent-sent"]').textContent).toContain(
      'Sent to the service that runs Example Agent. Trust agent.example.com?',
    )
  })

  it('posts the token and one of two words, and focuses neither button', async () => {
    const el = await render()
    const form = el.querySelector('[data-testid="consent-form"]')
    const buttons = [...form.querySelectorAll('button')]

    expect(form.getAttribute('method')).toBe('post')
    expect(form.getAttribute('action')).toBe('/oauth/authorize/consent')
    expect(form.querySelector('[name="_token"]').value).toBe('the-token')
    expect(buttons.map((button) => [button.name, button.value, button.type])).toEqual([
      ['decision', 'refuse', 'submit'],
      ['decision', 'allow', 'submit'],
    ])
    expect(buttons).not.toContain(document.activeElement)
  })

  it('says who registered a client that has no address', async () => {
    const el = await render({ host: null, lasts: { unit: 'hours', count: 24 } })

    expect(fact(el, 'host')).toBe('Registered by your organisation')
    expect(fact(el, 'lasts')).toBe('Up to 24 hours')
    page.unmount()

    const device = await render({ redirectHost: '127.0.0.1', onDevice: true })
    expect(fact(device, 'redirect')).toBe('An application on this device (127.0.0.1)')
  })

  it('offers no way on from a refused application', async () => {
    const t = {
      title: 'Waiting for approval',
      intro: ':client waits',
      refused_title: 'Not allowed',
      refused_intro: ':organisation refused :client',
      refused_later: 'Ask them.',
      later: 'Reload.',
      again: 'Check again',
      address: 'Its address is :host.',
    }
    const props = {
      client: 'Example Agent',
      host: 'agent.example.com',
      organisation: 'Acme',
      again: '/again',
      t,
    }
    page = await mount(AgentAwaitingApproval, { ...props, refused: false })
    expect(page.el.querySelector('a').getAttribute('href')).toBe('/again')
    page.unmount()

    page = await mount(AgentAwaitingApproval, { ...props, refused: true })
    expect(page.el.querySelector('a')).toBeNull()
    expect(page.el.textContent).toContain('Acme refused Example Agent')
  })
})
