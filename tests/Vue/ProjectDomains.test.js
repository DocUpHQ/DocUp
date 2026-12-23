// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { forms, messages, resetInertia, router } from './inertia-stub.js'
import { alertDialog, kitEnvironment, mount, projectNav, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Domains } = await import('../../resources/js/Pages/Projects/Domains.vue')

const t = messages({
  kind_names: { default_subdomain: 'Given by DocUp', custom: 'Your domain' },
  mode_names: { canonical: 'Main address', serve: 'Also served here' },
  state_names: { active: 'Live', pending: 'Waiting for DNS' },
  dns_title: 'DNS record for :host',
  dns_records: 'Records to add for :host',
  dns_other_records: 'Other records for :host',
  remove_title: 'Stop serving this project at :host?',
  remove_named: 'Remove :host',
  state_help: { close: 'Close' },
})

const BASE = '/o/acme/projects/guide/domains'

const given = {
  mount: 'm-1',
  domain: 'd-1',
  host: 'guide.docs.example',
  path_prefix: '',
  mode: 'canonical',
  kind: 'default_subdomain',
  state: 'active',
  serving: true,
  url: 'https://guide.docs.example/',
  dns: null,
}

const waiting = {
  mount: 'm-2',
  domain: 'd-2',
  host: 'docs.acme.example',
  path_prefix: '',
  mode: 'serve',
  kind: 'custom',
  state: 'pending',
  serving: false,
  url: 'https://docs.acme.example/',
  waiting: true,
  dns: {
    apex: false,
    required: [{ type: 'CNAME', name: 'docs.acme.example', value: 'abc.docs.example' }],
    alternatives: [{ type: 'TXT', name: '_docup-challenge.docs.acme.example', value: 'token-1' }],
  },
}

/*
 * RM-319 (§17 P48, D2). The addresses a project is served at. A domain
 * waiting for DNS shows the exact record to add, and removing an address
 * asks first.
 */
/*
 * Typed into the control a person uses, so a field bound to the wrong form
 * key, or to none, fails: setting the form object passed either way
 * (RM-773, B70-6).
 */
const type = (control, value, event = 'input') => {
  control.value = value
  control.dispatchEvent(new Event(event))
}

describe('Projects/Domains', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const render = (overrides = {}) =>
    mount(Domains, {
      nav: projectNav,
      organisation: { slug: 'acme' },
      project: { uuid: 'p-1', slug: 'guide', name: 'Guide' },
      addresses: [given, waiting],
      may: { manage: true },
      t,
      ...overrides,
    })

  const row = (host) => view.el.querySelector(`[data-address-row="${host}"]`)

  it('says what each address is, and its state in a word', async () => {
    view = await render()

    expect(row(given.host).textContent).toContain('Main address')
    expect(row(given.host).textContent).toContain('Given by DocUp')
    expect(row(given.host).querySelector('[data-address-state]').textContent.trim()).toBe('Live')

    expect(row(waiting.host).textContent).toContain('Also served here')
    expect(row(waiting.host).querySelector('[data-address-state]').dataset.addressState).toBe(
      'pending',
    )
  })

  it('links an address only when something answers there', async () => {
    view = await render()

    expect(row(given.host).querySelector('th a').getAttribute('href')).toBe(given.url)
    // 🛑 §8.10.4: nothing is served from a domain before its proof.
    expect(row(waiting.host).querySelector('th a')).toBeNull()
    expect(row(waiting.host).querySelector('th code').textContent).toBe(waiting.host)
  })

  // RM-343: every address's records, one press away, whatever its state.
  it('opens the records of a live domain of your own, and says so for DocUp’s', async () => {
    const live = { ...waiting, state: 'active', serving: true, waiting: false }
    view = await render({ addresses: [given, live] })

    expect(view.el.querySelector('[data-dns-for]')).toBeNull()
    expect(row(live.host).querySelector('[data-address-check]')).toBeNull()

    row(live.host).querySelector(`[data-dns-open="${live.host}"]`).click()
    await settle()
    const records = document.querySelector(`[data-dns-dialog="${live.host}"]`)
    expect(records.textContent).toContain('[dns_keep]')
    expect(records.textContent).toContain('abc.docs.example')

    row(given.host).querySelector(`[data-dns-open="${given.host}"]`).click()
    await settle()
    expect(document.querySelector(`[data-dns-dialog="${given.host}"]`).textContent).toContain(
      '[dns_given]',
    )
  })

  it('shows a waiting domain the record to add, and the one that can stand in for it', async () => {
    view = await render()

    const panel = view.el.querySelector(`[data-dns-for="${waiting.host}"]`)
    const cells = [...panel.querySelectorAll('tbody tr')].map((tr) =>
      [...tr.children].map((cell) => cell.textContent.trim()),
    )

    expect(panel.textContent).toContain('DNS record for docs.acme.example')
    expect(cells).toEqual([
      ['CNAME', 'docs.acme.example', 'abc.docs.example'],
      ['TXT', '_docup-challenge.docs.acme.example', 'token-1'],
    ])
    // Not at an apex: the second record is instead of the first.
    expect(panel.textContent).toContain('[dns_instead]')
    expect(panel.textContent).not.toContain('[dns_route]')
    // Values to copy, never links.
    expect(panel.querySelector('a')).toBeNull()
    expect(view.el.querySelector(`[data-dns-for="${given.host}"]`)).toBeNull()
  })

  it('words the other records differently at an apex, where they carry the traffic', async () => {
    view = await render({
      addresses: [
        {
          ...waiting,
          host: 'acme.example',
          dns: {
            apex: true,
            required: [{ type: 'TXT', name: '_docup-challenge.acme.example', value: 'token-1' }],
            alternatives: [{ type: 'A', name: 'acme.example', value: '203.0.113.7' }],
          },
        },
      ],
    })

    const panel = view.el.querySelector('[data-dns-for="acme.example"]')

    expect(panel.textContent).toContain('[dns_route]')
    expect(panel.textContent).not.toContain('[dns_instead]')
  })

  it('shows one record panel a domain, however many addresses are on it', async () => {
    view = await render({
      addresses: [waiting, { ...waiting, mount: 'm-3', path_prefix: '/v2' }],
    })

    expect(view.el.querySelectorAll('[data-dns-for]')).toHaveLength(1)
  })

  it('asks the server to look for the record, and shows what it answered', async () => {
    view = await render()

    expect(view.el.querySelector(`[data-address-check="${given.host}"]`)).toBeNull()

    const check = view.el.querySelector(`[data-address-check="${waiting.host}"]`)
    check.click()
    await settle()

    expect(router.post).toHaveBeenCalledWith(`${BASE}/d-2/verify`, {}, expect.any(Object))
    // Not pressable again while the answer is on its way.
    expect(check.disabled).toBe(true)

    const visit = router.post.mock.calls[0][2]
    visit.onError({ verify: 'DocUp did not find the DNS record. (domain.proof_missing)' })
    visit.onFinish()
    await settle()

    const refusal = view.el.querySelector('[data-testid="domains-refusal"]')
    expect(refusal.getAttribute('role')).toBe('alert')
    expect(refusal.textContent).toContain('domain.proof_missing')
    expect(check.disabled).toBe(false)
  })

  it('asks before removing an address, by name, and never offers to remove DocUp’s own', async () => {
    view = await render()

    expect(view.el.querySelector(`[data-address-remove="${given.host}"]`)).toBeNull()

    const remove = view.el.querySelector(`[data-address-remove="${waiting.host}"]`)
    expect(remove.getAttribute('aria-label')).toBe('Remove docs.acme.example')

    remove.click()
    await settle()

    expect(alertDialog().textContent).toContain('Stop serving this project at docs.acme.example?')
    expect(router.delete).not.toHaveBeenCalled()

    expect(router.delete).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()

    expect(router.delete).toHaveBeenCalledWith(`${BASE}/mounts/m-2`, expect.any(Object))
  })

  it('adds a domain from the form', async () => {
    view = await render()
    const [form] = forms

    type(view.el.querySelector('[data-testid="add-domain"] [name="host"]'), 'help.acme.example')
    await settle()
    expect(form.host).toBe('help.acme.example')
    view.el
      .querySelector('[data-testid="add-domain"]')
      .dispatchEvent(new Event('submit', { cancelable: true }))

    expect(form.post).toHaveBeenCalledWith(BASE, expect.any(Object))

    form.errors = { host: 'That is not a hostname DocUp can use. (domain.host_malformed)' }
    await settle()

    expect(view.el.querySelector('#host-error').textContent).toContain('domain.host_malformed')
    expect(view.el.querySelector('#host').getAttribute('aria-invalid')).toBe('true')
  })

  it('offers somebody who may not manage domains nothing to press, and says why', async () => {
    view = await render({
      may: { manage: false },
      addresses: [given, { ...waiting, dns: null, waiting: false }],
    })

    expect(view.el.querySelector('[data-address-check]')).toBeNull()
    expect(view.el.querySelector('[data-address-remove]')).toBeNull()
    expect(view.el.querySelector('[data-testid="add-domain"]')).toBeNull()
    expect(view.el.querySelector('[data-dns-for]')).toBeNull()
    expect(view.el.querySelector('[data-dns-open]')).toBeNull()
    expect(view.el.textContent).toContain('[no_manage]')
    // The list itself is still there.
    expect(row(waiting.host)).not.toBeNull()
  })

  it('says so when the project has no address', async () => {
    view = await render({ addresses: [] })

    expect(view.el.textContent).toContain('[empty]')
    expect(view.el.querySelector('table')).toBeNull()
  })
})
