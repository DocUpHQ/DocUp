// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { messages, pageErrors, resetInertia, router } from './inertia-stub.js'
import { kitEnvironment, mount, projectNav, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: ApiReferences } =
  await import('../../resources/js/Pages/Projects/ApiReferences.vue')

const t = messages({
  inherit: 'Project default (:renderer)',
  renderer_redoc: 'ReDoc',
  renderer_swagger_ui: 'Swagger UI',
})

const petstore = {
  component: '01a29400-0000-7000-8000-000000000001',
  component_key: 'guide',
  name: 'petstore',
  title: 'Petstore',
  versions: ['latest', 'v1'],
  renderer: null,
  effective_renderer: 'redoc',
  try_it_out_origins: [],
  servers: ['https://api.example.com'],
}

/*
 * SPEC 8.23.4: the renderer is set per project, with a per-reference override
 * keyed by component and reference name. The page only collects the choice;
 * the server holds the rules.
 */
describe('Projects/ApiReferences', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => {
    resetInertia()
    window.history.replaceState({}, '', '/o/acme/projects/guide/api-references')
  })
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const render = (overrides = {}) =>
    mount(ApiReferences, {
      nav: projectNav,
      project: { uuid: 'p-1', slug: 'guide', name: 'Guide' },
      renderers: ['redoc', 'swagger_ui'],
      default_renderer: 'redoc',
      references: [petstore],
      t,
      ...overrides,
    })

  // RM-704: Laravel names a refused origin by its position.
  it('says why one origin was refused', async () => {
    pageErrors['origins.1'] = 'The origins.1 field must not be greater than 300 characters.'
    view = await render()

    expect(view.el.querySelector('[data-testid="api-references-error"]').textContent).toContain(
      'must not be greater than 300 characters',
    )
  })

  it('lists each reference with its versions and its viewer, inheriting by default', async () => {
    view = await render()

    const row = view.el.querySelector('[data-reference-row="petstore"]')
    expect(row.textContent).toContain('Petstore')
    expect(row.textContent).toContain('latest, v1')
    expect(row.querySelector('[data-testid="reference-renderer"]').value).toBe('')
    expect(row.textContent).toContain('Project default (ReDoc)')
  })

  it('saves the project default to its own path', async () => {
    view = await render()

    const select = view.el.querySelector('[data-testid="default-renderer"]')
    select.value = 'swagger_ui'
    select.dispatchEvent(new Event('change'))
    await settle()
    view.el.querySelector('form').dispatchEvent(new Event('submit'))

    expect(router.put).toHaveBeenCalledWith(
      '/o/acme/projects/guide/api-references',
      { renderer: 'swagger_ui' },
      expect.anything(),
    )
  })

  it('saves one reference by component and name, and an empty choice inherits', async () => {
    view = await render({ references: [{ ...petstore, renderer: 'swagger_ui' }] })

    const row = view.el.querySelector('[data-reference-row="petstore"]')
    const select = row.querySelector('[data-testid="reference-renderer"]')
    select.value = ''
    select.dispatchEvent(new Event('change'))
    await settle()
    row.querySelector('form').dispatchEvent(new Event('submit'))

    expect(router.put).toHaveBeenCalledWith(
      `/o/acme/projects/guide/api-references/${petstore.component}/petstore`,
      { renderer: null },
      expect.anything(),
    )
  })

  // SPEC 8.23.7: the document's servers are suggestions, never applied by themselves.
  it('offers the document servers for Try it out, and saves only what is in the box', async () => {
    view = await render()

    const row = view.el.querySelector('[data-reference-row="petstore"]')
    const form = row.querySelector('[data-testid="try-it-out"]')
    expect(form.querySelector('textarea').value).toBe('')

    form.querySelector('[data-testid="suggestion"]').click()
    await settle()
    expect(form.querySelector('textarea').value).toBe('https://api.example.com')

    form.dispatchEvent(new Event('submit'))
    expect(router.put).toHaveBeenCalledWith(
      `/o/acme/projects/guide/api-references/${petstore.component}/petstore/try-it-out`,
      { origins: ['https://api.example.com'] },
      expect.anything(),
    )
  })

  // RM-786 (B40-15): "Saved" goes when a save starts and stays away when one is refused.
  it('shows saved for the last save alone', async () => {
    view = await render()
    view.el.querySelector('form').dispatchEvent(new Event('submit'))
    const options = router.put.mock.calls[0][2]

    options.onSuccess()
    await settle()
    expect(view.el.querySelector('[data-testid="api-references-saved"]')).not.toBeNull()

    options.onStart()
    options.onError()
    await settle()
    expect(view.el.querySelector('[data-testid="api-references-saved"]')).toBeNull()
  })

  // RM-786 (B40-14): two components may each have a reference of one name.
  it('gives every field its own id when two references share a name', async () => {
    view = await render({
      references: [petstore, { ...petstore, component: '01a29400-0000-7000-8000-000000000002' }],
    })

    const ids = [...view.el.querySelectorAll('[id]')].map((element) => element.id)
    expect(new Set(ids).size).toBe(ids.length)
    for (const label of view.el.querySelectorAll('label[for^="try-it-out-"]')) {
      expect(view.el.querySelectorAll(`[id="${label.htmlFor}"]`)).toHaveLength(1)
    }
  })

  it('says what to do when there is nothing to choose for', async () => {
    view = await render({ references: [] })

    expect(view.el.querySelector('table')).toBeNull()
    expect(view.el.textContent).toContain('[references_empty]')
  })
})
