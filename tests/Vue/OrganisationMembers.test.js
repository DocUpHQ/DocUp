// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { forms, messages, pageFlash, resetInertia, router } from './inertia-stub.js'
import { alertDialog, kitEnvironment, mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Members } = await import('../../resources/js/Pages/Organisations/Members.vue')

const t = messages({
  roles: { org_admin: 'Administrator', org_member: 'Member', project_writer: 'Writer' },
  on_project: ':role on :project',
  remove_role_named: 'Remove :role from :name',
  remove_question: 'Take “:role” away from :name?',
  withdraw_named: 'Withdraw the invitation to :email',
  withdraw_question: 'Withdraw the invitation to :email?',
  issued_title: 'Send this link to :email',
  status: { granted: 'Role given.' },
  role_help: {
    open: 'What can each role do?',
    title: 'What each role can do',
    close: 'Close',
    organisation: 'Organisation',
    project: 'One project',
    describe: { org_admin: 'Runs it.', org_member: 'Sees it.', project_writer: 'Publishes.' },
  },
})

/*
 * RM-320 (§17 P48 D3, §8.2.3, §8.2.4, §12.1). The organisation's people and
 * invitations: roles in words, asking before taking access away, and an
 * invitation's link shown once.
 */
describe('Organisations/Members', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const render = (overrides = {}) =>
    mount(Members, {
      organisation: { slug: 'acme' },
      people: [
        {
          id: 'u-1',
          name: 'Ada',
          email: 'ada@example.com',
          roles: [
            { id: 'r-1', role: 'org_admin', project: null },
            { id: 'r-2', role: 'project_writer', project: 'Guide' },
          ],
        },
      ],
      invitations: [
        {
          id: 'i-1',
          email: 'new@example.com',
          role: 'org_member',
          project: null,
          expires_on: '2027-01-01',
        },
      ],
      roles: [
        { value: 'org_admin', project: false },
        { value: 'org_member', project: false },
        { value: 'project_writer', project: true },
      ],
      projects: [{ id: 'p-1', name: 'Guide' }],
      me: 'u-1',
      may: { assign: true, invite: true },
      t,
      ...overrides,
    })

  // RM-342: both forms offer the same help, listing only the roles offered here.
  it('explains every role it offers, from both forms', async () => {
    view = await render()

    const buttons = [...view.el.querySelectorAll('[data-help-open]')]
    expect(buttons).toHaveLength(2)
    expect(buttons[0].textContent).toContain('What can each role do?')

    buttons[1].click()
    await settle()

    const help = document.querySelector('[data-help-dialog]')
    expect(help.textContent).toContain('What each role can do')
    const listed = [...help.querySelectorAll('[data-role-definition]')]
    expect(listed.map((d) => d.dataset.roleDefinition)).toEqual([
      'org_admin',
      'org_member',
      'project_writer',
    ])
    expect(listed[0].textContent).toContain('Administrator')
    expect(listed[0].textContent).toContain('Runs it.')
    expect(help.textContent).toContain('One project')
  })

  // 🛑 RM-341: the only administrator's role is not offered for removal.
  it('does not offer to remove the only administrator', async () => {
    view = await render({
      people: [
        {
          id: 'u-1',
          name: 'Ada',
          email: 'ada@example.com',
          roles: [
            { id: 'r-1', role: 'org_admin', project: null, last_admin: true },
            { id: 'r-2', role: 'project_writer', project: 'Guide', last_admin: false },
          ],
        },
      ],
    })

    const admin = view.el.querySelector('[data-role="r-1"]')
    expect(admin.querySelector('[data-role-remove]')).toBeNull()
    expect(admin.querySelector('[data-role-last-admin]').textContent).toContain('[last_admin]')
    expect(view.el.querySelector('[data-role="r-2"] [data-role-remove]')).not.toBeNull()
  })

  it('names each role in words, with its project, and marks you', async () => {
    view = await render()

    const row = view.el.querySelector('[data-person="u-1"]')
    expect(row.querySelector('[data-role="r-1"]').textContent).toContain('Administrator')
    expect(row.querySelector('[data-role="r-2"]').textContent).toContain('Writer on Guide')
    expect(row.textContent).toContain('[you]')
  })

  it('asks before taking a role away, by name', async () => {
    view = await render()

    const remove = view.el.querySelector('[data-role-remove="r-2"]')
    expect(remove.getAttribute('aria-label')).toBe('Remove Writer on Guide from Ada')

    remove.click()
    await settle()
    expect(alertDialog().textContent).toContain('Take “Writer on Guide” away from Ada?')
    expect(router.delete).not.toHaveBeenCalled()

    expect(router.delete).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()
    expect(router.delete).toHaveBeenCalledWith('/o/acme/members/roles/r-2', expect.any(Object))
  })

  it('asks before withdrawing an invitation', async () => {
    view = await render()

    view.el.querySelector('[data-invitation-withdraw="i-1"]').click()
    await settle()
    expect(alertDialog().textContent).toContain('Withdraw the invitation to new@example.com?')

    expect(router.delete).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()
    expect(router.delete).toHaveBeenCalledWith(
      '/o/acme/members/invitations/i-1',
      expect.any(Object),
    )
  })

  it('asks for a project only for a project role, and sends none otherwise', async () => {
    view = await render()
    const [granting] = forms

    granting.role = 'org_member'
    await settle()
    expect(view.el.querySelector('#grant-project')).toBeNull()

    granting.role = 'project_writer'
    await settle()
    expect(view.el.querySelector('#grant-project')).not.toBeNull()

    view.el.querySelector('[data-testid="grant-form"]').dispatchEvent(new Event('submit'))
    expect(granting.post).toHaveBeenCalledWith('/o/acme/members/roles', expect.any(Object))
    expect(
      granting.transformer({ user: 'u-1', role: 'org_member', project: 'p-1' }).project,
    ).toBeNull()
    expect(
      granting.transformer({ user: 'u-1', role: 'project_writer', project: 'p-1' }).project,
    ).toBe('p-1')
  })

  it('creates an invitation, and shows its link once with a copy button', async () => {
    pageFlash.issued = { email: 'new@example.com', url: 'https://docs.test/invitations/abc' }
    view = await render()
    const [, inviting] = forms

    view.el.querySelector('[data-testid="invite-form"]').dispatchEvent(new Event('submit'))
    expect(inviting.post).toHaveBeenCalledWith('/o/acme/members/invitations', expect.any(Object))

    const issued = view.el.querySelector('[data-testid="issued-invitation"]')
    expect(issued.textContent).toContain('Send this link to new@example.com')
    expect(issued.textContent).toContain('https://docs.test/invitations/abc')
    expect(issued.querySelector('[data-invitation-copy]')).not.toBeNull()
  })

  it('offers a reader nothing to change, and says so', async () => {
    view = await render({ may: { assign: false, invite: false }, invitations: [] })

    expect(view.el.querySelector('[data-role-remove]')).toBeNull()
    expect(view.el.querySelector('[data-testid="grant-form"]')).toBeNull()
    expect(view.el.querySelector('[data-testid="invite-form"]')).toBeNull()
    expect(view.el.querySelector('[role="note"]').textContent).toContain('[no_manage]')
  })

  it('shows a refusal as an alert', async () => {
    view = await render({ errors: { member: 'That is the organisation’s last administrator.' } })

    const refusal = view.el.querySelector('[data-testid="members-refusal"]')
    expect(refusal.getAttribute('role')).toBe('alert')
    expect(refusal.textContent).toContain('last administrator')
  })
})
