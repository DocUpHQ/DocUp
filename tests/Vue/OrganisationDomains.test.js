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

  it('links a waiting domain to its record, and only a waiting one (RM-343)', async () => {
    view = await render()

    const show = view.el.querySelector('[data-domain-show-dns="docs.example.com"]')
    expect(show.tagName).toBe('A')
    expect(show.getAttribute('aria-label')).toBe('[show_dns_named]')
    const target = view.el.querySelector(show.getAttribute('href'))
    expect(target.getAttribute('data-dns-for')).toBe('docs.example.com')
    expect(view.el.querySelector('[data-domain-show-dns="guide.acme.docs.example.net"]')).toBeNull()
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
