// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { messages, resetInertia, router } from './inertia-stub.js'
import { kitEnvironment, mount, projectNav, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Agents } = await import('../../resources/js/Pages/Projects/Agents.vue')

const t = messages({
  crawlers_honest: 'These are requests. Only access control stops a crawler.',
  choice_inherit: 'Installation default (:default)',
  choices: { allow: 'Allow', refuse: 'Ask them to stay away' },
  kinds: { training: 'Training', search: 'Search', user: 'User' },
  agents_named: 'Named in robots.txt: :agents.',
  exposure_choices: { inherit: 'As the organisation', exposed: 'Exposed', hidden: 'Hidden' },
  exposed_no: 'AI agents cannot read this project.',
})

const crawlers = {
  reviewed: '2026-12-20',
  kinds: [
    {
      kind: 'training',
      choice: 'inherit',
      effective: 'allow',
      installation: 'allow',
      agents: ['GPTBot', 'ClaudeBot'],
    },
    {
      kind: 'search',
      choice: 'refuse',
      effective: 'refuse',
      installation: 'allow',
      agents: ['OAI-SearchBot'],
    },
    {
      kind: 'user',
      choice: 'allow',
      effective: 'allow',
      installation: 'refuse',
      agents: ['ChatGPT-User'],
    },
  ],
}

/*
 * SPEC 8.24.17: three separate choices, the installation's default named on
 * `inherit`, and the sentence that says robots.txt is a request.
 */
describe('Projects/Agents', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => {
    resetInertia()
    window.history.replaceState({}, '', '/o/acme/projects/guide/agents')
  })
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const render = (overrides = {}) =>
    mount(Agents, {
      nav: projectNav,
      project: { slug: 'guide', name: 'Guide' },
      crawlers,
      exposure: { agent_exposure: 'inherit', organisation_access: 'opt_in', exposed: false },
      hidden: { pages: [], total: 0, limit: 500 },
      t,
      ...overrides,
    })

  it('shows each kind with its own choice and the agents it names', async () => {
    view = await render()

    expect(view.el.querySelector('[data-testid="ai-crawlers-training"]').value).toBe('inherit')
    expect(view.el.querySelector('[data-testid="ai-crawlers-search"]').value).toBe('refuse')
    expect(view.el.querySelector('[data-testid="ai-crawlers-user"]').value).toBe('allow')
    expect(view.el.textContent).toContain('Named in robots.txt: GPTBot, ClaudeBot.')
    expect(view.el.textContent).toContain('Installation default (Ask them to stay away)')
  })

  it('says that these are requests and only access control stops a crawler', async () => {
    view = await render()

    expect(view.el.querySelector('[data-testid="ai-crawlers-honest"]').textContent).toContain(
      'Only access control stops a crawler.',
    )
  })

  // SPEC 8.24.1: the project's own say, and what it comes to once the organisation's applies.
  it('shows whether agents reach the project and saves its exposure', async () => {
    view = await render()

    expect(view.el.querySelector('[data-testid="agent-exposure-state"]').textContent).toContain(
      'AI agents cannot read this project.',
    )
    const select = view.el.querySelector('[data-testid="agent-exposure-choice"]')
    select.value = 'exposed'
    select.dispatchEvent(new Event('change'))
    await settle()
    view.el.querySelector('[data-testid="agent-exposure"] form').dispatchEvent(new Event('submit'))

    expect(router.put).toHaveBeenCalledWith(
      '/o/acme/projects/guide/agents',
      { agent_exposure: 'exposed' },
      expect.anything(),
    )
  })

  it('saves all three choices to the page’s own path', async () => {
    view = await render()

    const training = view.el.querySelector('[data-testid="ai-crawlers-training"]')
    training.value = 'refuse'
    training.dispatchEvent(new Event('change'))
    await settle()
    view.el.querySelector('[data-testid="ai-crawlers"] form').dispatchEvent(new Event('submit'))

    expect(router.put).toHaveBeenCalledWith(
      '/o/acme/projects/guide/agents',
      { training: 'refuse', search: 'refuse', user: 'allow' },
      expect.anything(),
    )
  })
})
