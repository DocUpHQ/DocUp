// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/*
 * WCAG 2.4.7 in Windows high contrast (RM-784, B39-17). Forced colours
 * remove box shadows, so a Tailwind `ring` is no focus indicator there, and
 * `outline-none` in Tailwind 4 removes the outline too. Two controls showed
 * nothing where the focus was. Every control that takes the outline away puts
 * one back on `focus-visible`, and none removes it on focus.
 */
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = join(__dirname, '..', '..', 'resources', 'js')

function vueFiles(directory) {
  return readdirSync(directory).flatMap((name) => {
    const path = join(directory, name)
    if (statSync(path).isDirectory()) return vueFiles(path)
    return name.endsWith('.vue') ? [path] : []
  })
}

describe('a focused control keeps an outline', () => {
  const files = vueFiles(root)

  it('reads the components', () => {
    expect(files.length).toBeGreaterThan(50)
  })

  it('never removes the outline on focus', () => {
    const offenders = files.filter((file) =>
      /\bfocus(?:-visible)?:outline-none\b/.test(readFileSync(file, 'utf8')),
    )
    expect(offenders).toEqual([])
  })

  it('puts an outline back wherever it takes one away', () => {
    const offenders = files.filter((file) => {
      const source = readFileSync(file, 'utf8')
      // A programmatic focus target (tabindex="-1") is not a control.
      const withoutTargets = source.replace(/<[^>]*tabindex="-1"[^>]*>/g, '')
      return (
        /(?<![\w:-])outline-none\b/.test(withoutTargets) &&
        !/focus-visible:outline-(?:solid|2)\b/.test(withoutTargets)
      )
    })
    expect(offenders).toEqual([])
  })
})
