// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { forms, messages, resetInertia, router } from './inertia-stub.js'
import { alertDialog, kitEnvironment, mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Teams } = await import('../../resources/js/Pages/Organisations/Teams.vue')
const { default: Team } = await import('../../resources/js/Pages/Organisations/Team.vue')

const t = messages({
  status: { added: 'Added to the team.' },
  someone: 'A person no longer here',
  remove_named: 'Remove :name from the team',
  remove_question: 'Remove :name from “:team”?',
  delete_question: 'Delete “:team”?',
})

const organisation = { slug: 'acme', name: 'Acme' }

/*
 * RM-320 (§17 P48 D3, §8.2.3). The teams list and one team: what a reader
 * sees, what a manager may change, and removing or deleting asking first.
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

describe('Organisations/Teams', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const teams = [{ name: 'Writers', slug: 'writers', members: 2, members_label: '2 people' }]

  it('links each team to its page and says how many people it has', async () => {
    view = await mount(Teams, { organisation, teams, may: { manage: true }, t })

    const row = view.el.querySelector('[data-team="writers"]')
    expect(row.querySelector('a').getAttribute('href')).toBe('/o/acme/teams/writers')
    expect(row.textContent).toContain('2 people')
  })

  it('offers a reader no form and says why', async () => {
    view = await mount(Teams, { organisation, teams, may: { manage: false }, t })

    expect(view.el.querySelector('[data-testid="team-form"]')).toBeNull()
    expect(view.el.querySelector('[role="note"]').textContent).toContain('[no_manage]')
  })

  it('creates a team from the form', async () => {
    view = await mount(Teams, { organisation, teams: [], may: { manage: true }, t })

    expect(view.el.textContent).toContain('[empty]')
    view.el.querySelector('[data-testid="team-form"]').dispatchEvent(new Event('submit'))
    expect(forms[0].post).toHaveBeenCalledWith('/o/acme/teams', expect.any(Object))
  })

  /*
   * RM-785 (B39-9): the address field's pattern compiles with the `v` flag,
   * as browsers compile it, and answers as the server's rule does
   * (App\Composition\CollectionAlias::PATTERN, at most 64 characters).
   */
  it('checks the address as the server does, with a pattern browsers accept', async () => {
    view = await mount(Teams, { organisation, teams: [], may: { manage: true }, t })

    const field = view.el.querySelector('input[name="slug"]')
    const browser = new RegExp(`^(?:${field.getAttribute('pattern')})$`, 'v')
    const server = /^[a-z0-9]([a-z0-9_-]*[a-z0-9])?$/

    for (const slug of [
      'docs',
      'docs-writers',
      'docs_writers',
      'a',
      'Docs Team',
      '-docs',
      'docs_',
      'docs--a',
    ]) {
      expect(browser.test(slug), slug).toBe(server.test(slug))
    }
    expect(field.getAttribute('maxlength')).toBe('64')
  })
})

describe('Organisations/Team', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const render = (overrides = {}) =>
    mount(Team, {
      organisation,
      team: { name: 'Writers', slug: 'writers' },
      members: [
        { id: 'm-1', name: 'Ada', email: 'ada@example.com' },
        { id: 'm-2', name: null, email: null },
      ],
      candidates: [{ id: 'u-3', name: 'Grace', email: 'grace@example.com' }],
      may: { manage: true },
      t,
      ...overrides,
    })

  it('lists its people, and says so for one who has gone', async () => {
    view = await render()

    expect(view.el.querySelector('[data-member="m-1"]').textContent).toContain('ada@example.com')
    expect(view.el.querySelector('[data-member="m-2"]').textContent).toContain(
      'A person no longer here',
    )
  })

  it('asks before removing a person, by name', async () => {
    view = await render()

    const remove = view.el.querySelector('[data-member-remove="m-1"]')
    expect(remove.getAttribute('aria-label')).toBe('Remove Ada from the team')

    remove.click()
    await settle()
    expect(alertDialog().textContent).toContain('Remove Ada from “Writers”?')
    expect(router.delete).not.toHaveBeenCalled()

    expect(router.delete).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()
    expect(router.delete).toHaveBeenCalledWith(
      '/o/acme/teams/writers/members/m-1',
      expect.any(Object),
    )
  })

  it('adds a chosen person, and renames the team', async () => {
    view = await render()
    const [adding, renaming] = forms

    expect(view.el.querySelector('#team-person').textContent).toContain('Grace (grace@example.com)')
    type(view.el.querySelector('[data-testid="member-form"] select[name="user"]'), 'u-3', 'change')
    await settle()
    expect(adding.user).toBe('u-3')
    await settle()
    view.el.querySelector('[data-testid="member-form"]').dispatchEvent(new Event('submit'))
    expect(adding.post).toHaveBeenCalledWith('/o/acme/teams/writers/members', expect.any(Object))

    expect(renaming.name).toBe('Writers')
    type(view.el.querySelector('[data-testid="rename-form"] [name="name"]'), 'Editors')
    await settle()
    expect(renaming.name).toBe('Editors')
    view.el.querySelector('[data-testid="rename-form"]').dispatchEvent(new Event('submit'))
    expect(renaming.patch).toHaveBeenCalledWith('/o/acme/teams/writers', expect.any(Object))
  })

  it('asks before deleting the team', async () => {
    view = await render()

    view.el.querySelector('[data-team-delete]').click()
    await settle()
    expect(alertDialog().textContent).toContain('Delete “Writers”?')

    expect(router.delete).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()
    expect(router.delete).toHaveBeenCalledWith('/o/acme/teams/writers')
  })

  it('offers a reader nothing to change', async () => {
    view = await render({ may: { manage: false }, candidates: [] })

    expect(view.el.querySelector('[data-member-remove]')).toBeNull()
    expect(view.el.querySelector('[data-testid="member-form"]')).toBeNull()
    expect(view.el.querySelector('[data-team-delete]')).toBeNull()
  })

  it('shows what the last change did, and a refusal as an alert', async () => {
    view = await render({ status: 'added', errors: { team: 'Refused (team.already_member)' } })

    expect(view.el.querySelector('[data-testid="team-status"]').textContent).toContain(
      'Added to the team.',
    )
    expect(view.el.querySelector('[data-testid="team-refusal"]').getAttribute('role')).toBe('alert')
  })
})
