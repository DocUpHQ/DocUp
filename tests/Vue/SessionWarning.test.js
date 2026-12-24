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
    reload.mockReset()
    visit.mockClear()
    window.localStorage.clear()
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
          unreachable_title: 'Cannot reach DocUp',
          unreachable: 'Nothing was lost.',
          retry: 'Try again',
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

  // RM-344, RM-697: at the limit the server is asked. An ended session
  // answers with the sign-in page; a live one keeps the page, and what was
  // typed in it, where it is.
  it('asks the server at the idle limit, and stays when the session is alive', async () => {
    page = await mount(SessionWarning)
    await pass(899)
    expect(reload).not.toHaveBeenCalled()
    await pass(1)
    expect(reload).toHaveBeenCalledOnce()
    expect(reload.mock.calls[0][0]).toMatchObject({ only: ['session'] })
    expect(visit, 'never sent to /login unasked').not.toHaveBeenCalled()

    restart()
    await nextTick()
    expect(dialog().open, 'a live session closes the warning').toBe(false)
  })

  it('says so when the server cannot be reached, and asks again', async () => {
    reload.mockImplementation((options) => {
      options.onNetworkError?.()
      options.onFinish?.()
    })
    page = await mount(SessionWarning)
    await pass(900)
    expect(reload).toHaveBeenCalledOnce()
    expect(dialog().textContent).toContain('Cannot reach DocUp')
    expect(visit).not.toHaveBeenCalled()
    await pass(10)
    expect(reload, 'asked again after a pause').toHaveBeenCalledTimes(2)
  })

  // RM-697: work in one tab keeps every tab's warning away.
  it('counts from the last request any tab made', async () => {
    page = await mount(SessionWarning)
    await pass(700)
    window.localStorage.setItem('docup.session.last-request', String(Date.now()))
    await pass(200)
    expect(dialog().open, 'another tab had just made a request').toBeFalsy()
    expect(reload).not.toHaveBeenCalled()
    await pass(580)
    expect(dialog().open).toBe(true)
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
    expect(reload).not.toHaveBeenCalled()
    await pass(1)
    expect(reload).toHaveBeenCalledOnce()
    expect(reload.mock.calls[0][0]).toMatchObject({ only: ['session'] })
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
