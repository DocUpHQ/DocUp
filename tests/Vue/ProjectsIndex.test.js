// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { mount } from './mount.js'

const visit = vi.fn()
vi.mock('@inertiajs/vue3', () => ({
  Head: { render: () => null },
  Link: {
    props: { href: { type: String, default: '#' } },
    setup:
      (props, { slots }) =>
      () =>
        h('a', { href: props.href }, slots.default?.()),
  },
  router: { visit: (...args) => visit(...args) },
}))

const { default: Index } = await import('../../resources/js/Pages/Projects/Index.vue')

const t = new Proxy(
  {},
  {
    get: (_, key) =>
      typeof key === 'string' && !key.startsWith('__v') && key !== 'then' && key !== 'toJSON'
        ? `[${key}]`
        : undefined,
    has: () => true,
  },
)

/*
 * RM-323 (§17 P48). The maintainer's review: "when I click a project, I'm not
 * taken to the dashboard for that project". Each project is now a row that
 * opens its page, wherever on the row the click lands.
 */
describe('Projects/Index', () => {
  let view

  beforeEach(() => visit.mockClear())
  afterEach(() => view?.unmount())

  const projects = [
    {
      uuid: 'p-1',
      slug: 'guide',
      name: 'Guide',
      visibility: 'public',
      can_open: true,
      default_version: 'latest',
    },
    {
      uuid: 'p-2',
      slug: 'handbook',
      name: 'Handbook',
      visibility: 'restricted',
      can_open: true,
      default_version: null,
    },
    {
      uuid: 'p-3',
      slug: 'sealed',
      name: 'Sealed',
      visibility: 'restricted',
      can_open: false,
      default_version: null,
    },
  ]

  const render = (overrides = {}) =>
    mount(Index, { organisation: { slug: 'acme', name: 'Acme' }, projects, t, ...overrides })

  const row = (slug) => view.el.querySelector(`[data-project-row="${slug}"]`)

  it('links each project by name to its own page', async () => {
    view = await render()

    const link = row('guide').querySelector('th a, td a')
    expect(link.textContent.trim()).toBe('Guide')
    expect(link.getAttribute('href')).toBe('/o/acme/projects/guide')
  })

  it('opens the project from a click anywhere on its row', async () => {
    view = await render()

    row('guide').querySelector('code').click()

    expect(visit).toHaveBeenCalledTimes(1)
    expect(visit).toHaveBeenCalledWith('/o/acme/projects/guide')
  })

  // The link navigates by itself; the row must not navigate a second time.
  it('leaves a click on the link to the link', async () => {
    view = await render()

    const link = row('guide').querySelector('a')
    // jsdom cannot follow a link, and says so loudly.
    link.addEventListener('click', (event) => event.preventDefault())
    link.click()

    expect(visit).not.toHaveBeenCalled()
  })

  // Somebody copying a slug drags across the row and lets go on it.
  it('does not open the project when the click ended a text selection', async () => {
    view = await render()
    vi.spyOn(window, 'getSelection').mockReturnValue({ toString: () => 'guide' })

    row('guide').querySelector('code').click()

    expect(visit).not.toHaveBeenCalled()
    vi.restoreAllMocks()
  })

  /*
   * 🛑 §12: a project this person may not view is listed, as it was before,
   * but it is no door: no link, no click, and nothing about its versions.
   */
  it('makes no door of a project the person may not open', async () => {
    view = await render()

    expect(row('sealed').querySelector('a')).toBeNull()
    expect(row('sealed').textContent).toContain('[hidden]')

    row('sealed').querySelector('code').click()
    expect(visit).not.toHaveBeenCalled()
  })

  it('names the default version, or says there is none', async () => {
    view = await render()

    expect(row('guide').textContent).toContain('latest')
    expect(row('handbook').textContent).toContain('[no_default_version]')
    expect(row('sealed').textContent).not.toContain('[no_default_version]')
  })

  // The "Open" links would otherwise all read the same to a screen reader.
  it('gives each row its own name for the open link', async () => {
    view = await render({
      t: new Proxy({ open_named: 'Open :name' }, { get: (m, k) => m[k] ?? t[k], has: () => true }),
    })

    expect(row('guide').querySelector('a[aria-label]').getAttribute('aria-label')).toBe(
      'Open Guide',
    )
  })

  it('says so when there are no projects', async () => {
    view = await render({ projects: [] })

    expect(view.el.querySelector('table')).toBeNull()
    expect(view.el.textContent).toContain('[empty]')
  })

  it('offers the repositories page only to somebody who may manage them', async () => {
    view = await render()
    expect(view.el.querySelector('a[href="/o/acme/repositories"]')).toBeNull()
    view.unmount()

    view = await render({ can_manage_repositories: true })
    expect(view.el.querySelector('a[href="/o/acme/repositories"]')).not.toBeNull()
  })

  // RM-319: the way to a new project is on the list of projects, and only for
  // somebody the server says may create one.
  it('offers a new project only to somebody who may create one', async () => {
    view = await render()
    expect(view.el.querySelector('[data-new-project]')).toBeNull()
    view.unmount()

    view = await render({ can_create: true })
    const link = view.el.querySelector('[data-new-project]')

    expect(link.getAttribute('href')).toBe('/o/acme/new-project')
    expect(link.textContent.trim()).toBe('[new]')
  })
})
