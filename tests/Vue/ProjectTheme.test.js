// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { messages, pageErrors, resetInertia, router } from './inertia-stub.js'
import { kitEnvironment, mount, projectNav, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Theme } = await import('../../resources/js/Pages/Projects/Theme.vue')

const t = messages()

describe('Projects/Theme', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => {
    resetInertia()
    window.history.replaceState({}, '', '/o/acme/projects/guide/theme')
  })
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const render = () =>
    mount(Theme, {
      t,
      project: { uuid: 'p-1', slug: 'guide', name: 'Guide' },
      nav: projectNav,
      revisions: [{ id: 'tr-1', revision_number: 2, state: 'draft', contrast_verdict: 'pass' }],
      live_tokens: { 'colour-accent': { light: '#0b5cad', dark: '#7ab8ff' } },
      token_names: ['colour-accent'],
      versions: [{ slug: 'latest', language: 'en' }],
      asset_kinds: ['logo'],
    })

  // RM-704: a refused label is said beside the field, which is marked required.
  it('says beside the label field why an upload was refused', async () => {
    pageErrors.label = 'The label field is required.'
    view = await render()

    const input = view.el.querySelector('#asset-label')
    expect(input.required).toBe(true)
    expect(input.getAttribute('aria-invalid')).toBe('true')
    expect(view.el.querySelector('[data-testid="theme-assets"]').textContent).toContain(
      'The label field is required.',
    )
  })

  // RM-786 (B40-13): a preview keeps the page, and so the editor's unsaved tokens.
  it('keeps unsaved tokens through a preview', async () => {
    view = await render()

    const editor = view.el.querySelector('#theme-tokens')
    editor.value = '{"colour-accent": {"light": "#123456", "dark": "#abcdef"}}'
    editor.dispatchEvent(new Event('input'))
    await settle()

    const preview = [...view.el.querySelectorAll('button')].find((button) =>
      button.textContent.includes('[preview]'),
    )
    preview.click()
    await settle()

    expect(router.get).toHaveBeenCalledTimes(1)
    expect(router.get.mock.calls[0][2]).toMatchObject({ preserveState: true })
    expect(editor.value).toContain('#123456')
  })

  // RM-786 (B40-17): a second press before the answer saves nothing more.
  it('saves a draft once however often it is pressed', async () => {
    view = await render()

    const form = view.el.querySelector('[data-testid="save-draft"]').closest('form')
    form.dispatchEvent(new Event('submit'))
    router.post.mock.calls[0][2].onStart()
    await settle()

    expect(view.el.querySelector('[data-testid="save-draft"]').disabled).toBe(true)
    form.dispatchEvent(new Event('submit'))
    expect(router.post).toHaveBeenCalledTimes(1)

    router.post.mock.calls[0][2].onFinish()
    await settle()
    expect(view.el.querySelector('[data-testid="save-draft"]').disabled).toBe(false)
  })
})
