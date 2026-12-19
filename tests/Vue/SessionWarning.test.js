// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, reactive } from 'vue'
import { modalDialogs, mount } from './mount.js'

const reload = vi.fn()
const visit = vi.fn()
let restart
const page_ = reactive({ props: { session: null } })

vi.mock('@inertiajs/vue3', () => ({
  router: {
    reload: (...args) => reload(...args),
    visit: (...args) => visit(...args),
    on: (event, listener) => {
      expect(event).toBe('success')
      restart = listener

      return () => {}
    },
  },
  usePage: () => page_,
}))

const { default: SessionWarning } = await import('../../resources/js/Layouts/SessionWarning.vue')

/*
 * §9.5.1 (WCAG 2.2.1): warned before §8.13.3's idle limit, and able to stay.
 * jsdom has no modal dialogs, so the two methods are stood in for here; the
 * browser test in tests/Browser opens the real one.
 */
describe('SessionWarning', () => {
  let page

  beforeEach(() => {
    vi.useFakeTimers()
    reload.mockClear()
    visit.mockClear()
    signedIn(null)
    modalDialogs()
  })

  afterEach(() => {
    page?.unmount()
    vi.useRealTimers()
  })

  const signedIn = (left) => {
    page_.props = {
      session: {
        idle_seconds: 900,
        ends_in_seconds: left,
        t: {
          title: 'Still there?',
          stay: 'Stay',
          close: 'Close',
          ending_title: 'Ending soon',
          ending: ':minutes min left',
        },
      },
    }
  }
  const pass = async (seconds) => {
    vi.advanceTimersByTime(seconds * 1000)
    await nextTick()
    await nextTick()
  }
  const dialog = () => page.el.querySelector('dialog')

  it('warns two minutes before the end, and not sooner', async () => {
    page = await mount(SessionWarning)
    await pass(779)
    expect(dialog().open).toBeFalsy()
    await pass(1)
    expect(dialog().open).toBe(true)
    expect(dialog().textContent).toContain('Still there?')
  })

  it('asks the server for the session again, and goes quiet when it answers', async () => {
    page = await mount(SessionWarning)
    await pass(800)
    dialog().querySelector('button').click()
    expect(reload).toHaveBeenCalledWith({ only: ['session'] })
    expect(dialog().open, 'still open until the server has answered').toBe(true)

    restart()
    expect(dialog().open).toBe(false)
    await pass(779)
    expect(dialog().open).toBe(false)
    await pass(1)
    expect(dialog().open).toBe(true)
  })

  // RM-344: not a message over a page whose session has gone, whose next
  // click would fail; the sign-in page, which the server tells why.
  it('goes to the sign-in page when the session has ended', async () => {
    page = await mount(SessionWarning)
    await pass(899)
    expect(visit).not.toHaveBeenCalled()
    await pass(1)
    expect(visit).toHaveBeenCalledExactlyOnceWith('/login')
    await pass(5)
    expect(visit, 'once, not on every tick').toHaveBeenCalledOnce()
  })

  // §9.5.1 (WCAG 2.2.1, RM-281): the 12-hour limit, which no key press moves.
  it('says once, ten minutes before, that the session itself is ending', async () => {
    signedIn(700)
    page = await mount(SessionWarning)
    await pass(99)
    expect(dialog().open).toBeFalsy()
    await pass(1)
    expect(dialog().open).toBe(true)
    expect(dialog().textContent).toContain('Ending soon')
    expect(dialog().textContent).toContain('10 min left')

    restart()
    expect(dialog().open, 'a request does not make it untrue').toBe(true)

    dialog().querySelector('button').click()
    expect(reload).not.toHaveBeenCalled()
    expect(dialog().open).toBe(false)
    restart()
    await pass(599)
    expect(dialog().open, 'said once').toBe(false)
    expect(visit).not.toHaveBeenCalled()
    await pass(1)
    expect(visit).toHaveBeenCalledExactlyOnceWith('/login')
  })

  it('counts from the server’s figure, and keeps counting when a request brings no new one', async () => {
    signedIn(1200)
    page = await mount(SessionWarning)
    await pass(500)
    restart()
    await pass(99)
    expect(dialog().open).toBeFalsy()
    await pass(1)
    expect(dialog().textContent).toContain('Ending soon')
  })

  it('warns again in a new session', async () => {
    signedIn(600)
    page = await mount(SessionWarning)
    await pass(1)
    dialog().querySelector('button').click()
    signedIn(43200)
    restart()
    await nextTick()
    await pass(1)
    expect(dialog().open).toBe(false)
    signedIn(590)
    restart()
    await nextTick()
    await pass(1)
    expect(dialog().textContent).toContain('Ending soon')
  })

  it('is not on a page nobody is signed in to', async () => {
    page_.props = { session: null }
    page = await mount(SessionWarning)
    await pass(1000)
    expect(dialog()).toBe(null)
  })
})
