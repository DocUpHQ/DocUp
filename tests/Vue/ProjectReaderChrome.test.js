// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { messages, pageErrors, resetInertia } from './inertia-stub.js'
import { kitEnvironment, mount, projectNav } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: ReaderChrome } = await import('../../resources/js/Pages/Projects/ReaderChrome.vue')

describe('Projects/ReaderChrome', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  // RM-704: a refused search selector is said beside its field.
  it('says beside the search selector why it was refused', async () => {
    pageErrors.addons_search_selector = 'The selector must not be greater than 200 characters.'
    view = await mount(ReaderChrome, {
      t: messages(),
      project: { uuid: 'p-1', slug: 'guide', name: 'Guide' },
      nav: projectNav,
      settings: { version_order: ['latest'] },
      chrome_modes: ['injected', 'off'],
      comparators: ['semver', 'manual'],
      version_slugs: ['latest'],
    })

    const input = view.el.querySelector('#search-selector')
    expect(input.getAttribute('maxlength')).toBe('200')
    expect(input.getAttribute('aria-invalid')).toBe('true')
    expect(input.getAttribute('aria-describedby')).toContain('search-selector-error')
    expect(document.getElementById('search-selector-error').textContent).toContain(
      'must not be greater than 200 characters',
    )
  })
})
