// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/**
 * The dashboard's light or dark appearance (RM-323, §17 P48).
 *
 * `kit.css` gives every colour as a light and dark pair, and follows the
 * system preference until the person chooses. A choice is recorded as
 * `data-theme` on the root element, which the stylesheet reads, and kept in
 * localStorage.
 *
 * 🛑 The browser keeps it, not the server. It is how one screen looks, so it
 * is not account data, and a cookie would be sent with every request to a
 * server that has no use for it.
 *
 * 🛑 `app.js` calls {@link applyStoredTheme} before the application mounts.
 * The page is empty until then, so nobody sees it drawn in one scheme and
 * then the other.
 */

export const THEME_STORAGE_KEY = 'docup.theme'

/** `system` is the absence of a choice, so it is never written to the root. */
export const THEMES = ['system', 'light', 'dark']

/**
 * The stored choice, or `system` when there is none, when storage is refused
 * (private browsing), or when what is stored is not one of the three.
 *
 * @returns {'system'|'light'|'dark'}
 */
export function storedTheme() {
  try {
    const value = window.localStorage.getItem(THEME_STORAGE_KEY)

    return THEMES.includes(value) ? value : 'system'
  } catch {
    return 'system'
  }
}

/**
 * Put a choice on the root element.
 *
 * @param {'system'|'light'|'dark'} theme
 */
export function applyTheme(theme) {
  const root = document.documentElement

  if (theme === 'light' || theme === 'dark') {
    root.dataset.theme = theme
  } else {
    delete root.dataset.theme
  }
}

/** Apply whatever was chosen before, once, at start-up. */
export function applyStoredTheme() {
  applyTheme(storedTheme())
}

/**
 * Record a choice and apply it. An unknown value is treated as `system`, so
 * nothing but the three ever reaches the attribute or the store.
 *
 * @param {string} theme
 * @returns {'system'|'light'|'dark'} what was applied
 */
export function chooseTheme(theme) {
  const chosen = THEMES.includes(theme) ? theme : 'system'

  try {
    if (chosen === 'system') {
      window.localStorage.removeItem(THEME_STORAGE_KEY)
    } else {
      window.localStorage.setItem(THEME_STORAGE_KEY, chosen)
    }
  } catch {
    // Storage refused: the choice lasts for this page.
  }

  applyTheme(chosen)

  return chosen
}
