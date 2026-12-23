// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { forms, messages, resetInertia, router } from './inertia-stub.js'
import { alertDialog, kitEnvironment, mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Domains } = await import('../../resources/js/Pages/Organisations/Domains.vue')

const t = messages({
  state_names: { pending: 'Waiting for DNS', active: 'Live' },
  dns_title: 'DNS record for :host',
  release_named: 'Give up :host',
  release_question: 'Give up :host?',
  state_help: { close: 'Close' },
})

const dns = {
  apex: false,
  required: [{ type: 'CNAME', name: 'docs.example.com', value: 'acme.docs.example.net' }],
  alternatives: [],
}

/*
 * RM-320 (§17 P48 D3, §8.10). Every domain the organisation holds: what a
 * reader sees, the record a waiting one needs, and giving one up asking first.
 */
describe('Organisations/Domains', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const render = (overrides = {}) =>
    mount(Domains, {
      organisation: { slug: 'acme' },
      domains: [
        {
          id: 'd-1',
          host: 'docs.example.com',
          kind: 'custom',
          state: 'pending',
          projects: [{ slug: 'guide', name: 'Guide' }],
          waiting: true,
          dns,
        },
        {
          id: 'd-2',
          host: 'guide.acme.docs.example.net',
          kind: 'default_subdomain',
          state: 'active',
          projects: [],
          dns: null,
        },
      ],
      may: { manage: true },
      t,
      ...overrides,
    })

  it('names each domain, its state in words, and the projects it serves', async () => {
    view = await render()

    const row = view.el.querySelector('[data-domain-row="docs.example.com"]')
    expect(row.querySelector('[data-domain-state="pending"]').textContent).toContain(
      'Waiting for DNS',
    )
    expect(row.querySelector('a').getAttribute('href')).toBe('/o/acme/projects/guide/domains')
    expect(
      view.el.querySelector('[data-domain-row="guide.acme.docs.example.net"]').textContent,
    ).toContain('[no_projects]')
  })

  it('shows the record a waiting domain needs, as text', async () => {
    view = await render()

    const panel = view.el.querySelector('[data-dns-for="docs.example.com"]')
    expect(panel.textContent).toContain('DNS record for docs.example.com')
    expect(panel.textContent).toContain('acme.docs.example.net')
    expect(panel.querySelector('a')).toBeNull()
  })

  // RM-343: every domain's records, in any state, one press away.
  const openRecords = async (host) => {
    view.el.querySelector(`[data-dns-open="${host}"]`).click()
    await settle()

    return document.querySelector(`[data-dns-dialog="${host}"]`)
  }

  it('shows a waiting domain its records in a dialog as well as under the list', async () => {
    view = await render()

    const dialog = await openRecords('docs.example.com')
    expect(dialog.textContent).toContain('[dns_intro]')
    expect(dialog.textContent).toContain('acme.docs.example.net')
  })

  it('keeps a live domain’s records to hand, with no panel and no check', async () => {
    view = await render({
      domains: [
        {
          id: 'd-3',
          host: 'live.example.com',
          kind: 'custom',
          state: 'active',
          projects: [],
          waiting: false,
          dns,
        },
      ],
    })

    expect(view.el.querySelector('[data-dns-for]')).toBeNull()
    expect(view.el.querySelector('[data-domain-check]')).toBeNull()
    const dialog = await openRecords('live.example.com')
    expect(dialog.textContent).toContain('[dns_keep]')
    expect(dialog.textContent).toContain('acme.docs.example.net')
  })

  it('offers a check and the records to put back on a failing domain', async () => {
    view = await render({
      domains: [
        {
          id: 'd-4',
          host: 'bad.example.com',
          kind: 'custom',
          state: 'failing',
          projects: [],
          waiting: false,
          dns,
        },
      ],
    })

    expect(view.el.querySelector('[data-domain-check="bad.example.com"]')).not.toBeNull()
    expect((await openRecords('bad.example.com')).textContent).toContain('[dns_restore]')
  })

  it('says DocUp looks after the DNS of the address it gives', async () => {
    view = await render()

    const dialog = await openRecords('guide.acme.docs.example.net')
    expect(dialog.textContent).toContain('[dns_given]')
    expect(dialog.querySelector('table')).toBeNull()
  })

  it('never offers to give up the address DocUp gives a project', async () => {
    view = await render()

    expect(view.el.querySelector('[data-domain-release="docs.example.com"]')).not.toBeNull()
    expect(view.el.querySelector('[data-domain-release="guide.acme.docs.example.net"]')).toBeNull()
  })

  it('asks before giving a domain up, by name', async () => {
    view = await render()

    const release = view.el.querySelector('[data-domain-release="docs.example.com"]')
    expect(release.getAttribute('aria-label')).toBe('Give up docs.example.com')

    release.click()
    await settle()
    expect(alertDialog().textContent).toContain('Give up docs.example.com?')
    expect(router.delete).not.toHaveBeenCalled()

    expect(router.delete).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()
    expect(router.delete).toHaveBeenCalledWith('/o/acme/domains/d-1', expect.any(Object))
  })

  it('checks DNS for a waiting domain, and shows a refusal as an alert', async () => {
    view = await render()
    router.post.mockImplementation((url, data, options) => {
      options.onError({ verify: 'DocUp did not find the DNS record.' })
      options.onFinish()
    })

    view.el.querySelector('[data-domain-check="docs.example.com"]').click()
    await settle()

    expect(router.post).toHaveBeenCalledWith('/o/acme/domains/d-1/verify', {}, expect.any(Object))
    const refusal = view.el.querySelector('[data-testid="domains-refusal"]')
    expect(refusal.getAttribute('role')).toBe('alert')
    expect(refusal.textContent).toContain('DocUp did not find the DNS record.')
  })

  it('adds a domain from the form', async () => {
    view = await render()

    view.el.querySelector('[data-testid="add-domain"]').dispatchEvent(new Event('submit'))
    expect(forms[0].post).toHaveBeenCalledWith('/o/acme/domains', expect.any(Object))
  })

  it('offers a reader nothing to change, and no record', async () => {
    view = await render({
      may: { manage: false },
      domains: [
        {
          id: 'd-1',
          host: 'docs.example.com',
          kind: 'custom',
          state: 'pending',
          projects: [],
          dns: null,
        },
      ],
    })

    expect(view.el.querySelector('[data-domain-release]')).toBeNull()
    expect(view.el.querySelector('[data-domain-check]')).toBeNull()
    expect(view.el.querySelector('[data-testid="add-domain"]')).toBeNull()
    expect(view.el.querySelector('[data-dns-for]')).toBeNull()
    expect(view.el.querySelector('[role="note"]').textContent).toContain('[no_manage]')
  })
})
