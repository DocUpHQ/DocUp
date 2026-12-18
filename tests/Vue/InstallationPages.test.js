// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { forms, messages, resetInertia, router } from './inertia-stub.js'
import { kitEnvironment, mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Organisations } =
  await import('../../resources/js/Pages/Installation/Organisations.vue')
const { default: Health } = await import('../../resources/js/Pages/Installation/Health.vue')

const t = messages({
  open_label: 'Open :name',
  no_match: 'Nothing matches “:search”.',
  page_of: 'Page :current of :last, :total organisations',
  checked_at: 'Checked at :at.',
  states: { fail: 'Failing', warn: 'Warning', pending: 'Not yet checked', pass: 'Passing' },
})

/*
 * RM-321 (§17 P48 D4). The installation owner's pages: every organisation
 * and the form that creates one, and docup:doctor's checks with what needs
 * doing first, each result in words beside its colour.
 */
describe('Installation/Organisations', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const render = (overrides = {}) =>
    mount(Organisations, {
      organisations: [
        {
          id: 'o-1',
          slug: 'acme',
          name: 'Acme',
          projects: 2,
          timezone: 'Europe/London',
          created_at: '2026-12-18',
        },
      ],
      timezones: ['Europe/London', 'UTC'],
      pages: { current: 1, last: 1, total: 1, previous: null, next: null },
      search: '',
      status: null,
      t,
      ...overrides,
    })

  it('lists each organisation with its projects, and opens it by name', async () => {
    view = await render()

    const row = view.el.querySelector('[data-organisation="acme"]')
    expect(row.textContent).toContain('Acme')
    expect(row.textContent).toContain('2')
    expect(row.textContent).toContain('Europe/London')
    const open = row.querySelector('a')
    expect(open.getAttribute('href')).toBe('/o/acme')
    expect(open.getAttribute('aria-label')).toBe('Open Acme')
  })

  it('says so when there is none', async () => {
    view = await render({ organisations: [] })

    expect(view.el.textContent).toContain('[empty]')
    expect(view.el.querySelector('table')).toBeNull()
  })

  it('creates one with a name, an address and a time zone, UTC by default', async () => {
    view = await render()

    const form = forms.at(-1)
    expect(form.default_timezone).toBe('UTC')
    expect([...view.el.querySelectorAll('select option')].map((o) => o.value)).toEqual([
      'Europe/London',
      'UTC',
    ])

    form.name = 'Beta'
    form.slug = 'beta'
    view.el
      .querySelector('[data-testid="organisation-create-form"]')
      .dispatchEvent(new Event('submit'))
    await settle()

    expect(form.post).toHaveBeenCalledWith('/installation/organisations', { preserveScroll: true })
  })

  it('finds by name or address without leaving the page', async () => {
    view = await render()

    const input = view.el.querySelector('input[name="q"]')
    input.value = 'acme'
    input.dispatchEvent(new Event('input'))
    await settle()
    view.el.querySelector('[data-testid="organisation-search"]').dispatchEvent(new Event('submit'))
    await settle()

    expect(router.get).toHaveBeenCalledWith(
      '/installation/organisations',
      { q: 'acme' },
      { preserveState: true },
    )
  })

  it('says when a search finds nothing, and offers the whole list back', async () => {
    view = await render({
      organisations: [],
      search: 'zzz',
      pages: { current: 1, last: 1, total: 0 },
    })

    expect(view.el.textContent).toContain('Nothing matches “zzz”.')
    expect(view.el.querySelector('[data-organisation-search-clear]').getAttribute('href')).toBe(
      '/installation/organisations',
    )
    expect(view.el.querySelector('[data-testid="organisation-pages"]')).toBeNull()
  })

  it('pages through a long list', async () => {
    view = await render({
      pages: {
        current: 2,
        last: 3,
        total: 120,
        previous: '/installation/organisations?page=1',
        next: '/installation/organisations?page=3',
      },
    })

    const pages = view.el.querySelector('[data-testid="organisation-pages"]')
    expect(pages.getAttribute('aria-label')).toBe('[pages_label]')
    expect(pages.textContent).toContain('Page 2 of 3, 120 organisations')
    expect(pages.querySelector('[data-organisations-previous]').getAttribute('href')).toBe(
      '/installation/organisations?page=1',
    )
    expect(pages.querySelector('[data-organisations-next]').getAttribute('href')).toBe(
      '/installation/organisations?page=3',
    )
  })

  it('shows the refusal beside the address', async () => {
    view = await render()
    forms.at(-1).errors.slug = 'Another organisation already uses that address.'
    await settle()

    expect(view.el.textContent).toContain('Another organisation already uses that address.')
  })
})

describe('Installation/Health', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const checks = [
    { status: 'fail', check: 'Installation owner', detail: 'Nobody owns it.', ref: 'SPEC 12.1' },
    { status: 'warn', check: 'Mail delivery', detail: 'Mail goes to the log.', ref: 'SPEC 8.18.5' },
    { status: 'pass', check: 'Application key', detail: 'APP_KEY is set.', ref: 'SPEC 15.2' },
  ]

  it('shows each result as a word, in the order the server gave', async () => {
    view = await mount(Health, {
      checks,
      counts: { fail: 1, warn: 1, pass: 1 },
      checked_at: '2026-12-18 21:00:00 UTC',
      t,
    })

    const rows = [...view.el.querySelectorAll('[data-check-status]')]
    expect(rows.map((r) => r.dataset.checkStatus)).toEqual(['fail', 'warn', 'pass'])
    expect(rows[0].textContent).toContain('Failing')
    expect(rows[0].textContent).toContain('Installation owner')
    expect(rows[0].textContent).toContain('SPEC 12.1')
    expect(view.el.textContent).toContain('Checked at 2026-12-18 21:00:00 UTC.')
    expect(view.el.textContent).not.toContain('[all_pass]')
  })

  it('says so when everything passes', async () => {
    view = await mount(Health, {
      checks: [checks[2]],
      counts: { fail: 0, warn: 0, pass: 1 },
      checked_at: '2026-12-18 21:00:00 UTC',
      t,
    })

    expect(view.el.textContent).toContain('[all_pass]')
  })

  it('checks again without leaving the page', async () => {
    view = await mount(Health, { checks, counts: { fail: 1, warn: 1, pass: 1 }, t })

    view.el.querySelector('[data-health-again]').click()

    expect(router.reload).toHaveBeenCalledWith({ only: ['checks', 'counts', 'checked_at'] })
  })
})
