// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  applyStoredTheme,
  chooseTheme,
  storedTheme,
  THEME_STORAGE_KEY,
} from '../../resources/js/theme.js'
import { themeVariables } from '../../resources/js/branding.js'

/*
 * RM-323 (§17 P48): the dashboard follows the system's light or dark scheme
 * until the person chooses one. The choice is one attribute on the root
 * element, which `kit.css` reads, and one key in localStorage.
 */
describe('theme', () => {
  const root = document.documentElement

  afterEach(() => {
    window.localStorage.clear()
    delete root.dataset.theme
    vi.restoreAllMocks()
  })

  it('follows the system until somebody chooses', () => {
    applyStoredTheme()

    expect(storedTheme()).toBe('system')
    expect(root.hasAttribute('data-theme')).toBe(false)
  })

  it.each(['light', 'dark'])('records %s and puts it on the root element', (theme) => {
    expect(chooseTheme(theme)).toBe(theme)

    expect(root.dataset.theme).toBe(theme)
    expect(window.localStorage.getItem(THEME_STORAGE_KEY)).toBe(theme)
  })

  it('applies an earlier choice at start-up, before anything is drawn', () => {
    window.localStorage.setItem(THEME_STORAGE_KEY, 'dark')

    applyStoredTheme()

    expect(root.dataset.theme).toBe('dark')
  })

  it('goes back to the system by forgetting the choice, not by storing a third value', () => {
    chooseTheme('dark')

    expect(chooseTheme('system')).toBe('system')
    expect(root.hasAttribute('data-theme')).toBe(false)
    expect(window.localStorage.getItem(THEME_STORAGE_KEY)).toBeNull()
  })

  // The attribute is read by a stylesheet selector; nothing else may reach it.
  it('treats anything but the three as no choice', () => {
    window.localStorage.setItem(THEME_STORAGE_KEY, 'dark"] body { display: none } [x="')
    expect(storedTheme()).toBe('system')

    expect(chooseTheme('sepia')).toBe('system')
    expect(root.hasAttribute('data-theme')).toBe(false)
    expect(window.localStorage.getItem(THEME_STORAGE_KEY)).toBeNull()
  })

  it('still works for the page when the browser refuses storage', () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('refused')
    })
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('refused')
    })

    expect(storedTheme()).toBe('system')
    expect(chooseTheme('dark')).toBe('dark')
    expect(root.dataset.theme).toBe('dark')
  })

  /*
   * The sign-in page's installation colours are light and dark pairs. They
   * must resolve by the scheme the person chose, as the page's own classes
   * do, or a dark page gets the light brand colour.
   */
  it.each([
    ['light', 'light'],
    ['dark', 'dark'],
    ['system', 'light dark'],
  ])('resolves installation colours by the choice (%s)', (theme, scheme) => {
    chooseTheme(theme)

    expect(themeVariables({})['color-scheme']).toBe(scheme)
  })
})
