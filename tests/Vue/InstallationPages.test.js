// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { forms, messages, poll, resetInertia, router } from './inertia-stub.js'
import { nextTick } from 'vue'
import { kitEnvironment, mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Organisations } =
  await import('../../resources/js/Pages/Installation/Organisations.vue')
const { default: Health } = await import('../../resources/js/Pages/Installation/Health.vue')
const { default: AuditExport } =
  await import('../../resources/js/Pages/Installation/AuditExport.vue')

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
/*
 * Typed into the control a person uses, so a field bound to the wrong form
 * key, or to none, fails: setting the form object passed either way
 * (RM-773, B70-6).
 */
const type = (control, value, event = 'input') => {
  control.value = value
  control.dispatchEvent(new Event(event))
}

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

  // RM-331: the list comes first; the form waits behind a button.
  it('shows the list first, with the form behind a button', async () => {
    view = await render()

    expect(document.querySelector('[data-testid="organisation-create-form"]')).toBeNull()
    expect(view.el.querySelector('[data-organisation="acme"]')).not.toBeNull()
    expect(view.el.querySelector('[data-organisation-create-open]').textContent).toContain(
      '[create_open]',
    )
  })

  it('creates one with a name, an address and a time zone, UTC by default', async () => {
    view = await render()

    view.el.querySelector('[data-organisation-create-open]').click()
    await settle()

    const dialog = document.querySelector('[role="dialog"]')
    expect(dialog.textContent).toContain('[create_title]')
    expect(dialog.textContent).toContain('[create_intro]')

    const form = forms.at(-1)
    expect(form.default_timezone).toBe('UTC')
    expect([...dialog.querySelectorAll('select option')].map((o) => o.value)).toEqual([
      'Europe/London',
      'UTC',
    ])

    type(dialog.querySelector('[name="name"]'), 'Beta')
    type(dialog.querySelector('[name="slug"]'), 'beta')
    await settle()
    expect([form.name, form.slug]).toEqual(['Beta', 'beta'])
    dialog
      .querySelector('[data-testid="organisation-create-form"]')
      .dispatchEvent(new Event('submit'))
    await settle()

    expect(form.post).toHaveBeenCalledWith('/installation/organisations', {
      preserveScroll: true,
      preserveState: true,
      onSuccess: expect.any(Function),
    })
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

    // The dialog opens to show it, so the refusal is never hidden.
    expect(document.querySelector('[role="dialog"]').textContent).toContain(
      'Another organisation already uses that address.',
    )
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
    {
      status: 'fail',
      check: 'Installation owner',
      key: 'installation_owner',
      detail: 'Nobody owns it.',
    },
    { status: 'warn', check: 'Mail delivery', key: 'mail_delivery', detail: 'Mail to the log.' },
    { status: 'pass', check: 'Application key', key: 'application_key', detail: 'APP_KEY is set.' },
  ]
  const explained = {
    ...t,
    unexplained: 'A check.',
    explain: {
      installation_owner: { about: 'Someone owns it.', fix: 'Run docup:install.' },
      mail_delivery: { about: 'Mail can be sent.', fix: 'Check the mail settings.' },
      application_key: { about: 'The key is set.', fix: 'Set APP_KEY.' },
    },
  }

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
    expect(view.el.textContent).toContain('Checked at 2026-12-18 21:00:00 UTC.')
    expect(view.el.textContent).not.toContain('[all_pass]')
  })

  // RM-335: plain words first, what to do when it is not passing, and the
  // command's own text only as detail. No specification references.
  it('says what each check is for, and what to do when it is not passing', async () => {
    view = await mount(Health, {
      checks,
      counts: { fail: 1, warn: 1, pass: 1 },
      checked_at: '2026-12-18 21:00:00 UTC',
      t: explained,
    })

    const rows = [...view.el.querySelectorAll('[data-check-status]')]
    expect(rows[0].querySelector('[data-check-about]').textContent).toBe('Someone owns it.')
    expect(rows[0].querySelector('[data-check-fix]').textContent).toContain('Run docup:install.')
    expect(rows[1].querySelector('[data-check-fix]').textContent).toContain('Check the mail')
    expect(rows[2].querySelector('[data-check-fix]'), 'nothing to do when it passes').toBeNull()
    expect(rows[0].querySelector('details').textContent).toContain('Nobody owns it.')
    expect(rows[0].querySelector('details').open).toBe(false)
    expect(view.el.textContent).not.toMatch(/SPEC|§/)
    expect(view.el.querySelectorAll('thead th')).toHaveLength(3)
  })

  it('still says something true about a check it has no words for', async () => {
    view = await mount(Health, {
      checks: [{ status: 'pass', check: 'New check', key: 'new_check', detail: 'Fine.' }],
      counts: { fail: 0, warn: 0, pass: 1 },
      t: explained,
    })

    expect(view.el.querySelector('[data-check-about]').textContent).toBe('A check.')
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

    const button = view.el.querySelector('[data-health-again]')
    button.click()
    await nextTick()

    expect(router.reload).toHaveBeenCalledTimes(1)
    expect(router.reload.mock.calls[0][0].only).toEqual(['checks', 'counts', 'checked_at'])

    // RM-785 (B39-14): working, and no second run, until the reload finishes.
    expect(button.disabled).toBe(true)
    button.click()
    expect(router.reload).toHaveBeenCalledTimes(1)
    expect(view.el.querySelector('[data-testid="health-checked-at"]').getAttribute('role')).toBe(
      'status',
    )

    router.reload.mock.calls[0][0].onFinish()
    await nextTick()
    expect(button.disabled).toBe(false)
  })
})

/*
 * RM-336: the export list turns Ready without a manual refresh, by asking for
 * the list alone while something is pending, and an email is promised only
 * where this installation's mail leaves it.
 */
describe('Installation/AuditExport', () => {
  let view

  beforeEach(() => resetInertia())
  afterEach(() => view?.unmount())

  const t = messages({ intro: 'Intro.', mailed: 'Email too.', not_mailed: 'No email.' })
  const pending = { id: 'a', state: 'pending', at: 'now' }
  const ready = { id: 'b', state: 'ready', at: 'now', bytes: 10, expires: 'later' }

  /*
   * RM-785 (B39-13): it asks the state address, outside the step-up, and
   * never reloads the page, which is behind it.
   */
  it('asks the state address for the list while an export is being written', async () => {
    vi.useFakeTimers()
    const fetched = []
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url) => {
        fetched.push(url)
        return new Response(JSON.stringify({ exports: [ready] }), { status: 200 })
      }),
    )

    try {
      view = await mount(AuditExport, { exports: [pending], t })
      await vi.advanceTimersByTimeAsync(5000)
      await nextTick()

      expect(fetched).toEqual(['/installation/audit-export/state'])
      expect(poll.start).not.toHaveBeenCalled()
      expect(view.el.querySelector('[data-export-state]').dataset.exportState).toBe('ready')

      await vi.advanceTimersByTimeAsync(15000)
      expect(fetched).toHaveLength(1)
    } finally {
      vi.useRealTimers()
      vi.unstubAllGlobals()
    }
  })

  it('does not ask again when nothing is pending', async () => {
    const asked = vi.fn()
    vi.stubGlobal('fetch', asked)
    vi.useFakeTimers()

    try {
      view = await mount(AuditExport, { exports: [ready], t })
      await vi.advanceTimersByTimeAsync(20000)
      expect(asked).not.toHaveBeenCalled()
    } finally {
      vi.useRealTimers()
      vi.unstubAllGlobals()
    }
  })

  it('promises an email only where mail leaves', async () => {
    view = await mount(AuditExport, { exports: [], mailed: false, t })
    expect(view.el.textContent).toContain('No email.')
    expect(view.el.textContent).not.toContain('Email too.')
    view.unmount()

    view = await mount(AuditExport, { exports: [], mailed: true, t })
    expect(view.el.textContent).toContain('Email too.')
  })
})
