// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { describe, expect, it } from 'vitest'
import { initials } from '../../resources/js/names.js'

/* The letters on a monogram (RM-323): decoration beside a name, never instead of it. */
describe('initials', () => {
  it.each([
    ['Ada Lovelace', 'AL'],
    ['ada', 'A'],
    ['Contrast Sweep 5c97073b', 'C5'],
    ['  Jean-Luc   Picard  ', 'JP'],
    ['Éric Dupont', 'ÉD'],
  ])('reads %s as %s', (name, expected) => {
    expect(initials(name)).toBe(expected)
  })

  it('gives one letter when asked for one', () => {
    expect(initials('Acme Documentation', 1)).toBe('A')
  })

  it.each([[''], ['   '], [null], [undefined]])(
    'answers ? for a name with nothing in it',
    (name) => {
      expect(initials(name)).toBe('?')
    },
  )

  // Half of a surrogate pair is not a character, and draws as a box.
  it('keeps a character outside the basic plane whole', () => {
    expect(initials('𝒜da 😀')).toBe('𝒜😀')
  })
})
