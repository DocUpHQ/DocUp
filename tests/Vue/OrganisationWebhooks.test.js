// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { forms, messages, pageFlash, resetInertia, router } from './inertia-stub.js'
import { alertDialog, kitEnvironment, mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Webhooks } = await import('../../resources/js/Pages/Organisations/Webhooks.vue')
const { default: Webhook } = await import('../../resources/js/Pages/Organisations/Webhook.vue')

const t = messages({
  states: { active: 'Sending', disabled: 'Paused', auto_disabled: 'Paused after failures' },
  delivery_states: { dead: 'Gave up', delivered: 'Delivered' },
  open_named: 'Open :name',
  replay_named: 'Send the :event delivery again',
  response: 'Answered :status',
  status: { created: 'The endpoint was added.' },
})

const endpoint = {
  id: 'e-1',
  label: 'Release bot',
  url: 'https://receiver.test/docup',
  shape: 'docup',
  events: ['A build failed'],
  project: null,
  state: 'active',
  failures: 0,
  last_delivery_at: null,
  last_success_at: null,
}

/*
 * RM-320 (§17 P48 D3, §8.19.4). The organisation's outgoing webhooks: the
 * state in words, the signing secret shown once, and asking before a new
 * secret, a deletion or a replay.
 */
describe('Organisations/Webhooks', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const renderList = (overrides = {}) =>
    mount(Webhooks, {
      organisation: { slug: 'acme' },
      endpoints: [
        endpoint,
        { ...endpoint, id: 'e-2', label: null, url: 'hooks.slack.test', state: 'auto_disabled' },
      ],
      events: [
        { value: 'build.failed', label: 'A build failed' },
        { value: 'build.recovered', label: 'A build passed again' },
      ],
      shapes: ['docup', 'slack', 'teams'],
      projects: [{ id: 'p-1', name: 'Guide' }],
      may: { manage: true },
      t,
      ...overrides,
    })

  it('names each endpoint and says its state in words', async () => {
    view = await renderList()

    const row = view.el.querySelector('[data-endpoint="e-2"]')
    expect(row.textContent).toContain('hooks.slack.test')
    expect(row.textContent).toContain('Paused after failures')
    expect(row.querySelector('a').getAttribute('aria-label')).toBe('Open hooks.slack.test')
    expect(row.querySelector('a').getAttribute('href')).toBe('/o/acme/webhooks/e-2')
  })

  it('sends the events chosen, and no others', async () => {
    view = await renderList()
    const [form] = forms

    view.el.querySelector('[data-event="build.recovered"]').click()
    await settle()
    expect(form.events).toEqual(['build.recovered'])

    view.el.querySelector('[data-event="build.recovered"]').click()
    await settle()
    expect(form.events).toEqual([])

    view.el.querySelector('[data-testid="webhook-form"]').dispatchEvent(new Event('submit'))
    expect(form.post).toHaveBeenCalledWith('/o/acme/webhooks', expect.any(Object))
  })

  it('offers a reader nothing to change, and says so', async () => {
    view = await renderList({ may: { manage: false }, events: [], shapes: [], projects: [] })

    expect(view.el.querySelector('[data-testid="webhook-form"]')).toBeNull()
    expect(view.el.querySelector('[role="note"]').textContent).toContain('[no_manage]')
  })
})

describe('Organisations/Webhook', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const render = (overrides = {}) =>
    mount(Webhook, {
      organisation: { slug: 'acme' },
      endpoint,
      deliveries: [
        {
          id: 'd-1',
          event: 'A build failed',
          state: 'dead',
          attempts: 5,
          attempts_label: '5 attempts',
          response_status: 500,
          failure: 'The receiver answered 500.',
          created_at: '2026-12-18 19:00',
          replay: false,
          replayable: true,
          body: '{"event":"build.failed"}',
        },
      ],
      may: { manage: true },
      t,
      ...overrides,
    })

  it('shows the signing secret once, with a way to copy it', async () => {
    // Joined at run time so no commit carries a credential-shaped string (.gitleaks.toml).
    const secret = ['whsec', 'made', 'up'].join('_')
    const writeText = vi.fn(() => Promise.resolve())
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })

    pageFlash.secret = secret
    view = await render()

    const notice = view.el.querySelector('[data-testid="webhook-secret"]')
    expect(notice.querySelector('code').textContent).toBe(secret)
    notice.querySelector('[data-secret-copy]').click()
    await settle()
    expect(writeText).toHaveBeenCalledWith(secret)
    expect(notice.querySelector('[role="status"]').textContent).toContain('[copied]')
  })

  it('pauses at once, and asks before a new secret or a deletion', async () => {
    view = await render()

    view.el.querySelector('[data-endpoint-pause]').click()
    expect(router.patch).toHaveBeenCalledWith(
      '/o/acme/webhooks/e-1',
      { state: 'disabled' },
      expect.any(Object),
    )

    view.el.querySelector('[data-endpoint-rotate]').click()
    await settle()
    expect(alertDialog().textContent).toContain('[rotate_question]')
    expect(router.post).not.toHaveBeenCalled()
    expect(router.post).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()
    expect(router.post).toHaveBeenCalledWith('/o/acme/webhooks/e-1/secret', {}, expect.any(Object))

    view.el.querySelector('[data-endpoint-delete]').click()
    await settle()
    expect(router.delete).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()
    expect(router.delete).toHaveBeenCalledWith('/o/acme/webhooks/e-1')
  })

  it('replays a delivery that gave up, after asking, and shows what was sent', async () => {
    view = await render()

    const row = view.el.querySelector('[data-delivery="d-1"]')
    expect(row.textContent).toContain('Gave up')
    expect(row.textContent).toContain('5 attempts')
    expect(row.textContent).toContain('Answered 500')
    expect(row.querySelector('pre').textContent).toBe('{"event":"build.failed"}')

    const replay = row.querySelector('[data-delivery-replay="d-1"]')
    expect(replay.getAttribute('aria-label')).toBe('Send the A build failed delivery again')
    replay.click()
    await settle()
    expect(router.post).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()
    expect(router.post).toHaveBeenCalledWith(
      '/o/acme/webhooks/e-1/deliveries/d-1/replay',
      {},
      expect.any(Object),
    )
  })

  it('offers a reader no change and no body', async () => {
    view = await render({
      may: { manage: false },
      deliveries: [
        {
          id: 'd-1',
          event: 'A build failed',
          state: 'delivered',
          attempts: 1,
          attempts_label: 'One attempt',
          response_status: 200,
          failure: null,
          created_at: '2026-12-18 19:00',
          replay: false,
          replayable: false,
          body: null,
        },
      ],
    })

    expect(view.el.querySelector('[data-endpoint-pause]')).toBeNull()
    expect(view.el.querySelector('[data-endpoint-rotate]')).toBeNull()
    expect(view.el.querySelector('[data-delivery-replay]')).toBeNull()
    expect(view.el.querySelector('pre')).toBeNull()
  })
})
