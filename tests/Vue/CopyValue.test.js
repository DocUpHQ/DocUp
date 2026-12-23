// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest'
import { h, reactive } from 'vue'
import { kitEnvironment, mount, settle } from './mount.js'

const { default: CopyValue } = await import('../../resources/js/Components/CopyValue.vue')

const words = { copy: 'Copy', copied: 'Copied.', byHand: 'Copy it yourself.' }

/*
 * RM-786 (B40-16, B39-7): "Copied" only when the browser copied, and never
 * beside a value that has not been. A one-time secret left uncopied means
 * rotating it again.
 */
describe('CopyValue', () => {
  let view

  beforeAll(() => kitEnvironment())
  afterEach(() => {
    view?.unmount()
    vi.unstubAllGlobals()
  })

  const outcome = () => view.el.querySelector('[data-copy-outcome]').textContent.trim()

  it('says copied once the browser has, and forgets it for a new value', async () => {
    const writeText = vi.fn(async () => undefined)
    vi.stubGlobal('navigator', { clipboard: { writeText } })
    const props = reactive({ value: 'first-secret', ...words })
    view = await mount({ render: () => h(CopyValue, props) })

    view.el.querySelector('button').click()
    await settle()
    expect(writeText).toHaveBeenCalledWith('first-secret')
    expect(outcome()).toBe('Copied.')

    props.value = 'second-secret'
    await settle()
    expect(outcome()).toBe('')
  })

  it('never says copied without a clipboard, and asks for a copy by hand', async () => {
    vi.stubGlobal('navigator', {})
    view = await mount(CopyValue, { value: 'secret', ...words })

    view.el.querySelector('button').click()
    await settle()

    expect(outcome()).toBe('Copy it yourself.')
    expect(window.getSelection().toString()).toBe('secret')
  })

  it('never says copied when the browser refuses', async () => {
    vi.stubGlobal('navigator', {
      clipboard: { writeText: vi.fn(async () => Promise.reject(new Error('denied'))) },
    })
    view = await mount(CopyValue, { value: 'secret', ...words })

    view.el.querySelector('button').click()
    await settle()

    expect(outcome()).toBe('Copy it yourself.')
  })
})
