// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { messages, resetInertia, router } from './inertia-stub.js'
import { mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Search } = await import('../../resources/js/Pages/Organisations/Search.vue')

const t = messages({
  states: { published: 'Published' },
  results_for: 'Results for “:query”',
  none: 'Nothing you can open matches “:query”.',
  more: 'Only the first :count of each are shown.',
  build_named: 'Build :id',
})

const BUILD = '01a28a2e44d47353a420898654d6616d'

/*
 * RM-325 (§17 P48 D2b). The top bar's search, as a page. The server decides
 * what is listed; the page shows it grouped, says when nothing matched, and
 * searches again from its own field.
 */
describe('Organisations/Search', () => {
  let view

  beforeEach(() => resetInertia())
  afterEach(() => view?.unmount())

  const render = (overrides = {}) =>
    mount(Search, {
      organisation: { slug: 'acme', name: 'Acme' },
      query: 'guide',
      projects: [{ name: 'Guide', slug: 'guide', href: '/o/acme/projects/guide' }],
      versions: [
        {
          slug: 'guide-2',
          language: 'en',
          project: 'Guide',
          href: '/o/acme/projects/guide/versions',
        },
      ],
      builds: [
        {
          id: BUILD,
          project: 'Guide',
          version: 'latest',
          state: 'published',
          finished_at: '2026-12-18T09:00:00Z',
          href: `/o/acme/projects/guide/builds/${BUILD}`,
        },
      ],
      more: false,
      limit: 10,
      t,
      ...overrides,
    })

  const group = (name) => view.el.querySelector(`[data-search-group="${name}"]`)

  it('lists what was found, each a link to its own page', async () => {
    view = await render()

    expect(view.el.querySelector('[data-testid="results-for"]').textContent.trim()).toBe(
      'Results for “guide”',
    )
    expect(group('projects').querySelector('a').getAttribute('href')).toBe('/o/acme/projects/guide')
    expect(group('versions').querySelector('a').getAttribute('href')).toBe(
      '/o/acme/projects/guide/versions',
    )

    const build = group('builds').querySelector('a')
    expect(build.getAttribute('href')).toBe(`/o/acme/projects/guide/builds/${BUILD}`)
    // Named by the end of its identifier, as on the builds list.
    expect(build.textContent.trim()).toBe('54d6616d')
    expect(build.getAttribute('aria-label')).toBe('Build 54d6616d')
    expect(group('builds').querySelector('[data-build-state]').textContent.trim()).toBe('Published')
  })

  it('leaves out a kind with nothing found, and says so when nothing at all was', async () => {
    view = await render({ versions: [], builds: [] })
    expect(group('versions')).toBeNull()
    expect(group('builds')).toBeNull()
    expect(view.el.querySelector('[data-testid="search-none"]')).toBeNull()
    view.unmount()

    view = await render({ projects: [], versions: [], builds: [] })
    const none = view.el.querySelector('[data-testid="search-none"]')

    expect(none.textContent.trim()).toBe('Nothing you can open matches “guide”.')
    expect(none.getAttribute('role')).toBe('status')
  })

  it('says when there were more than it shows, by the server’s count', async () => {
    view = await render()
    expect(view.el.querySelector('[data-testid="search-more"]')).toBeNull()
    view.unmount()

    view = await render({ more: true, limit: 7 })
    expect(view.el.querySelector('[data-testid="search-more"]').textContent).toContain(
      'Only the first 7 of each are shown.',
    )
  })

  it('shows no results and no heading before anything is searched for', async () => {
    view = await render({ query: '', projects: [], versions: [], builds: [] })

    expect(view.el.querySelector('[data-testid="results-for"]')).toBeNull()
    expect(view.el.querySelector('[data-testid="search-none"]')).toBeNull()
    expect(view.el.querySelector('#q').value).toBe('')
  })

  it('searches again from its own field, starting from the last search', async () => {
    view = await render()
    const field = view.el.querySelector('#q')

    expect(field.value).toBe('guide')
    expect(view.el.querySelector(`label[for="q"]`).textContent.trim()).toBe('[label]')

    field.value = ' 54d6616d '
    field.dispatchEvent(new Event('input'))
    await settle()
    view.el
      .querySelector('[data-testid="search-form"]')
      .dispatchEvent(new Event('submit', { cancelable: true }))

    expect(router.get).toHaveBeenCalledWith('/o/acme/search', { q: '54d6616d' })
  })
})
