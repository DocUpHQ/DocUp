// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { forms, messages, resetInertia } from './inertia-stub.js'
import { kitEnvironment, mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Create } = await import('../../resources/js/Pages/Projects/Create.vue')

const t = messages({
  level_names: { public: 'Public', members: 'Members' },
  level_help: { public: 'Anyone, without signing in.' },
  schemes: { lang_and_version: 'Language, then version' },
})

/*
 * RM-319 (§17 P48, D2). The form that creates a project. It shows the address
 * the short name will make before the project exists, and says which two
 * choices cannot be changed afterwards.
 */
/*
 * Typed into the control a person uses, so a field bound to the wrong form
 * key, or to none, fails: setting the form object passed either way
 * (RM-773, B70-6).
 */
const type = (control, value, event = 'input') => {
  control.value = value
  control.dispatchEvent(new Event(event))
}

describe('Projects/Create', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => view?.unmount())

  const render = (overrides = {}) =>
    mount(Create, {
      organisation: { slug: 'acme', name: 'Acme' },
      apex: 'docs.example',
      levels: ['public', 'authenticated', 'members', 'restricted'],
      schemes: ['lang_and_version', 'multi_version', 'single_version'],
      defaults: { visibility: 'members', versioning_scheme: 'lang_and_version' },
      t,
      ...overrides,
    })

  const address = () => view.el.querySelector('[data-testid="address"]')

  it('starts from the installation’s defaults', async () => {
    view = await render()
    const [form] = forms

    expect(form.visibility).toBe('members')
    expect(form.versioning_scheme).toBe('lang_and_version')
    expect(view.el.querySelector('#visibility-members').getAttribute('aria-checked')).toBe('true')
    expect(view.el.querySelector('#scheme-lang_and_version').getAttribute('aria-checked')).toBe(
      'true',
    )
    // Every level and every layout is offered, named where a name was sent.
    expect(view.el.querySelectorAll('[id^="visibility-"][role="radio"]')).toHaveLength(4)
    expect(view.el.querySelectorAll('[id^="scheme-"][role="radio"]')).toHaveLength(3)
    expect(view.el.textContent).toContain('Anyone, without signing in.')
  })

  it('shows the address the short name will make, as it is typed', async () => {
    view = await render()
    const [form] = forms

    // Before a name is typed the address has a gap where it goes.
    expect(address().textContent).toContain('https://….docs.example/')

    type(view.el.querySelector('[data-testid="create-project"] [name="name"]'), 'Handbook')
    type(view.el.querySelector('[data-testid="create-project"] [name="slug"]'), '  handbook ')
    await settle()

    expect(form.name).toBe('Handbook')

    expect(address().textContent).toContain('https://handbook.docs.example/')
    // Text to read, never a link: the project does not exist yet.
    expect(address().querySelector('a')).toBeNull()
    expect(address().getAttribute('aria-live')).toBe('polite')
  })

  it('says so when the installation has no documentation domain', async () => {
    view = await render({ apex: null })

    expect(address().textContent).toContain('[address_none]')
    expect(address().textContent).not.toContain('https://')
  })

  it('warns when every project is created public whatever is chosen', async () => {
    view = await render()
    expect(view.el.textContent).not.toContain('[forced_public]')
    view.unmount()

    view = await render({ forced_public: true })
    expect(view.el.textContent).toContain('[forced_public]')
  })

  it('posts to the organisation’s projects', async () => {
    view = await render()
    const [form] = forms

    view.el
      .querySelector('[data-testid="create-project"]')
      .dispatchEvent(new Event('submit', { cancelable: true }))

    expect(form.post).toHaveBeenCalledWith('/o/acme/projects')
  })

  it('says what the server refused beside the field it is about', async () => {
    view = await render()
    const [form] = forms

    form.errors = { slug: 'Another project already has that short name. (project.slug_taken)' }
    await settle()

    const input = view.el.querySelector('#slug')
    const error = view.el.querySelector('#slug-error')

    expect(error.getAttribute('role')).toBe('alert')
    expect(error.textContent).toContain('project.slug_taken')
    expect(input.getAttribute('aria-invalid')).toBe('true')
    // The rule and the refusal are both tied to the field.
    expect(input.getAttribute('aria-describedby')).toBe('slug-help slug-error')
  })

  it('does not let the form be sent twice', async () => {
    view = await render()
    const [form] = forms
    const submit = view.el.querySelector('[data-testid="submit"]')

    expect(submit.disabled).toBe(false)
    form.processing = true
    await settle()

    expect(submit.disabled).toBe(true)
  })

  it('leads back to the list of projects', async () => {
    view = await render()

    const back = [...view.el.querySelectorAll('a')].map((a) => a.getAttribute('href'))

    expect(back.filter((href) => href === '/o/acme/projects')).toHaveLength(2)
  })
})
