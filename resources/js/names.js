// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/**
 * The letters a monogram shows for a name: the first letter of its first
 * word and of its last, or of only the first `count` words.
 *
 * Decoration beside the name, never instead of it: every monogram in the
 * dashboard is `aria-hidden` and has the full name next to it.
 *
 * Read by code point, so a name that starts with an emoji or a letter
 * outside the Basic Multilingual Plane gives a whole character and not half
 * of a surrogate pair.
 *
 * @param {unknown} name
 * @param {number} [count=2] how many letters at most
 * @returns {string} upper-cased, or `?` for a name with no letters in it
 */
export function initials(name, count = 2) {
  const words = String(name ?? '')
    .trim()
    .split(/\s+/)
    .filter(Boolean)

  if (words.length === 0) return '?'

  const first = Array.from(words[0])[0] ?? ''
  const last = count > 1 && words.length > 1 ? (Array.from(words[words.length - 1])[0] ?? '') : ''

  return (first + last).toUpperCase() || '?'
}
