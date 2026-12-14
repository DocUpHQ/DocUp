// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { describe, expect, it } from 'vitest'
import { fill } from '../../resources/js/messages.js'

/*
 * A page's messages arrive with their `:name` placeholders unreplaced, because
 * Laravel replaces only a single message it is asked for (§9.5.2, RM-71).
 */
describe('fill', () => {
  it('replaces each named placeholder', () => {
    expect(fill(':used of :max openings', { used: 1, max: 3 })).toBe('1 of 3 openings')
  })

  it('leaves a placeholder with no value as written', () => {
    expect(fill('starts in :wait', {})).toBe('starts in :wait')
  })

  it('does not replace inside a value it has already inserted', () => {
    expect(fill('by :who: :reason', { who: 'Dana', reason: 'see :who' })).toBe('by Dana: see :who')
  })

  it('stringifies a message that is not a string', () => {
    expect(fill(undefined)).toBe('undefined')
  })
})
