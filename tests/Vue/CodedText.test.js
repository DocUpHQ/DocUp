// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, describe, expect, it } from 'vitest'
import { mount } from './mount.js'

const { default: CodedText } = await import('../../resources/js/Components/CodedText.vue')

/*
 * A message with backtick-quoted `code` spans (§9.5.2, RM-71). The spans become
 * <code> elements; everything else stays text, markup included.
 */
describe('CodedText', () => {
  let page

  afterEach(() => page?.unmount())

  it('renders backtick spans as code and the rest as text', async () => {
    page = await mount(CodedText, { text: 'Pin `latest` and `stable` to the top' })

    expect([...page.el.querySelectorAll('code')].map((code) => code.textContent)).toEqual([
      'latest',
      'stable',
    ])
    expect(page.el.textContent).toBe('Pin latest and stable to the top')
  })

  it('never parses a message as markup', async () => {
    page = await mount(CodedText, { text: '<img src=x onerror=alert(1)> `<b>`' })

    expect(page.el.querySelector('img')).toBeNull()
    expect(page.el.querySelector('b')).toBeNull()
    expect(page.el.textContent).toBe('<img src=x onerror=alert(1)> <b>')
  })
})
