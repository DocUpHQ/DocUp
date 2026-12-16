// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { mount } from './mount.js'

const reload = vi.fn()
let restart
let session

vi.mock('@inertiajs/vue3', () => ({
  router: {
    reload: (...args) => reload(...args),
    on: (event, listener) => {
      expect(event).toBe('success')
      restart = listener

      return () => {}
    },
  },
  usePage: () => ({ props: { session } }),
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
    session = {
      idle_seconds: 900,
      t: { title: 'Still there?', stay: 'Stay', ended_title: 'Signed out', ended: ':minutes min' },
    }
    HTMLDialogElement.prototype.showModal = function () {
      this.open = true
    }
    HTMLDialogElement.prototype.close = function () {
      this.open = false
    }
  })

  afterEach(() => {
    page?.unmount()
    vi.useRealTimers()
  })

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

  it('says so when the session has ended', async () => {
    page = await mount(SessionWarning)
    await pass(900)
    expect(dialog().open).toBe(true)
    expect(dialog().textContent).toContain('Signed out')
    expect(dialog().textContent).toContain('15 min')
  })

  it('is not on a page nobody is signed in to', async () => {
    session = null
    page = await mount(SessionWarning)
    await pass(1000)
    expect(dialog()).toBe(null)
  })
})
