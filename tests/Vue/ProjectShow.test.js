// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import { mount, settle } from './mount.js'

const post = vi.fn()
const destroy = vi.fn()
let form

vi.mock('@inertiajs/vue3', () => ({
  router: { delete: (...args) => destroy(...args) },
  useForm: (fields) => {
    form = reactive({
      ...fields,
      errors: {},
      processing: false,
      post: (...args) => post(...args),
      reset: () => {},
    })
    return form
  },
}))

const { default: Show } = await import('../../resources/js/Pages/Projects/Show.vue')

/*
 * SPEC 8.12.20's break-glass control on the project page (RM-239). The page
 * offers it to installation owners, posts the reason to the route, shows a
 * refusal by its identifier, and lists the open windows with a way to close
 * each. It decides nothing: App\Access\BreakGlass does.
 */
describe('Project page: break-glass', () => {
  let page

  beforeEach(() => {
    post.mockClear()
    destroy.mockClear()
  })
  afterEach(() => page?.unmount())

  const base = {
    organisation: { slug: 'acme' },
    project: { slug: 'guide', name: 'Guide' },
  }

  const owner = (overrides = {}) => ({
    window_minutes: 15,
    min_reason: 40,
    max_reason: 500,
    max_per_hour: 3,
    opened_this_hour: 1,
    open: [],
    ...overrides,
  })

  it('is not offered to somebody who is not an installation owner', async () => {
    page = await mount(Show, { ...base, breakGlass: null })

    expect(page.el.querySelector('[data-testid="break-glass"]')).toBeNull()
  })

  it('posts the reason to the project route', async () => {
    page = await mount(Show, { ...base, breakGlass: owner() })

    form.reason = 'The search index is serving stale pages and I need to read them.'
    page.el.querySelector('[data-testid="break-glass-form"]').dispatchEvent(new Event('submit'))
    await settle()

    expect(post).toHaveBeenCalledTimes(1)
    expect(post.mock.calls[0][0]).toBe('/o/acme/projects/guide/break-glass')
    expect(page.el.textContent).toContain('1 of 3 openings used this hour')
  })

  it('shows a refusal by its reason', async () => {
    page = await mount(Show, { ...base, breakGlass: owner() })

    form.errors = {
      reason: 'a second factor has not been proven in this session',
      refusal: 'break_glass.second_factor_not_proven',
    }
    await settle()

    const refusal = page.el.querySelector('[data-testid="break-glass-refusal"]').textContent
    expect(refusal).toContain('second factor')
    expect(refusal).toContain('break_glass.second_factor_not_proven')
  })

  it('lists an open window and closes it by its id', async () => {
    page = await mount(Show, {
      ...base,
      breakGlass: owner({
        open: [
          {
            uuid: '0193-aaaa',
            opened_by: 'Dana',
            mine: false,
            reason: 'Restoring the release notes after a bad publish.',
            opened_at: '2026-12-13T17:00:00+00:00',
            expires_at: '2026-12-13T17:15:00+00:00',
          },
        ],
      }),
    })

    const open = page.el.querySelector('[data-testid="break-glass-open"]').textContent
    expect(open).toContain('Dana')
    expect(open).toContain('Restoring the release notes')

    page.el.querySelector('[data-testid="break-glass-close-0193-aaaa"]').click()
    await settle()

    expect(destroy).toHaveBeenCalledTimes(1)
    expect(destroy.mock.calls[0][0]).toBe('/o/acme/break-glass/0193-aaaa')
  })
})
