// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount, settle } from './mount.js'

vi.mock('@inertiajs/vue3', () => ({
  Head: { props: { title: { type: String, default: '' } }, render: () => null },
}))

const { default: AgentSignIn } = await import('../../resources/js/Pages/OAuth/AgentSignIn.vue')

const t = {
  title: 'Sign in to connect an AI agent',
  intro: ':client wants to read :organisation documentation for you.',
  docup: 'Sign in with your DocUp account',
  oidc: 'Sign in with :name',
  saml: 'Sign in with :name',
  password: 'Enter the password for :name',
  next: 'You will be asked to agree before anything is shared.',
}

const choices = [
  { kind: 'docup', name: '', href: '/oauth/authorize/docup' },
  { kind: 'oidc', name: 'Acme SSO', href: '/_/auth/oidc/start?agent=1' },
  { kind: 'password', name: 'Partner portal', href: '/_/auth/password?agent=2' },
]

/*
 * SPEC 8.24.8's sign-in choice (RM-361). The page decides nothing: each
 * choice is the server's, and the reader must see whose documentation an
 * agent will read before they prove who they are.
 */
describe('AgentSignIn', () => {
  let page

  afterEach(() => page?.unmount())

  const render = async () => {
    page = await mount(AgentSignIn, {
      client: 'Example Agent',
      organisation: 'Acme Docs',
      choices,
      t,
    })
    await settle()

    return page.el
  }

  it('names the client and the organisation before anyone signs in', async () => {
    const el = await render()

    expect(el.textContent).toContain('Example Agent wants to read Acme Docs documentation for you.')
    expect(el.textContent).toContain('You will be asked to agree before anything is shared.')
  })

  it("offers each choice as a plain link to the server's own leg", async () => {
    const el = await render()
    const links = [...el.querySelectorAll('[data-testid="agent-sign-in-choices"] a')]

    expect(links.map((link) => link.getAttribute('href'))).toEqual(
      choices.map((choice) => choice.href),
    )
    expect(links.map((link) => link.textContent.trim())).toEqual([
      'Sign in with your DocUp account',
      'Sign in with Acme SSO',
      'Enter the password for Partner portal',
    ])
  })
})
