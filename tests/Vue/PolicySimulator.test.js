// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { h } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, projectNav, settle } from './mount.js'

const get = vi.fn()
const simulatorErrors = {}
vi.mock('@inertiajs/vue3', () => ({
  usePage: () => ({ props: { errors: simulatorErrors } }),
  Link: {
    props: { href: { type: String, default: '#' } },
    setup:
      (props, { slots }) =>
      () =>
        h('a', { href: props.href }, slots.default?.()),
  },
  Head: { render: () => null },
  router: { get: (...args) => get(...args) },
}))

const { default: PolicySimulator } =
  await import('../../resources/js/Pages/Projects/PolicySimulator.vue')

/*
 * SPEC 8.12.25's simulator page (RM-163 Q-16). It must compute nothing about
 * access — the verdict is EffectiveAccess's, rendered — and it must ask the
 * question it shows. These tests hold it to both.
 */
describe('PolicySimulator', () => {
  let page

  beforeEach(() => get.mockClear())
  afterEach(() => {
    page?.unmount()
    Object.keys(simulatorErrors).forEach((key) => delete simulatorErrors[key])
  })

  /*
   * The page's copy arrives as `t` (§9.5.2, RM-71). The verdicts these tests
   * read are given in full, so the status is seen being filled. Every other
   * key answers with its own name in brackets.
   */
  const t = new Proxy(
    {
      unresolved: 'This URL resolves to nothing to authorise',
      allowed: 'Allowed',
      challenged: 'Challenged — :status',
      denied: 'Denied — :status',
      groups: '— groups: :groups',
      groups_lapsed: '(lapsed: no directory has confirmed them recently)',
    },
    {
      get: (messages, key) =>
        typeof key !== 'string' || key.startsWith('__v') || key === 'then' || key === 'toJSON'
          ? undefined
          : (messages[key] ?? `[${key}]`),
      has: () => true,
    },
  )

  const base = {
    t,
    organisation: { slug: 'acme' },
    project: { slug: 'guide' },
    nav: projectNav,
    hosts: [{ host: 'docs.acme.test', state: 'verified' }],
    asked: {},
  }

  const decision = (overrides) => ({
    status: 403,
    reason: 'policy',
    required: 'members',
    established: 'public',
    rule: null,
    satisfied_by: null,
    satisfied_by_binding: null,
    publicly_cacheable: false,
    ...overrides,
  })

  // RM-704: a refused address is said beside it, and the previous answer
  // is not left under the new question, where it read as its answer.
  it('says why an address was refused and shows no stale answer', async () => {
    simulatorErrors.address = 'The address field must be a valid IP address.'
    page = await mount(PolicySimulator, {
      ...base,
      answer: { summary: 'decided', identity_groups: [], unsimulatable: [], resolved: false },
    })

    expect(page.el.textContent).toContain('The address field must be a valid IP address.')
    expect(page.el.querySelector('[name="address"]').getAttribute('aria-invalid')).toBe('true')
    expect(page.el.querySelector('[data-testid="answer"]')).toBeNull()
  })

  it('asks anonymously by default, with no subject', async () => {
    page = await mount(PolicySimulator, base)

    page.el.querySelector('[data-testid="simulator-form"]').dispatchEvent(new Event('submit'))
    await settle()

    expect(get).toHaveBeenCalledTimes(1)
    const [url, query] = get.mock.calls[0]
    expect(url).toBe('/o/acme/projects/guide/policy/simulate')
    expect(query.identity).toBe('anonymous')
    expect(query.subject).toBe('')
    expect(query.host).toBe('docs.acme.test')
  })

  it.each([
    [{ resolved: false, rejection: 'no_project' }, 'resolves to nothing'],
    [{ resolved: true, decision: decision({ allowed: true, status: 200 }) }, 'Allowed'],
    [
      { resolved: true, decision: decision({ allowed: false, challenge: true, status: 401 }) },
      'Challenged — 401',
    ],
    [{ resolved: true, decision: decision({ allowed: false, challenge: false }) }, 'Denied — 403'],
    // Where the flags and the status code disagree, the flags win: a page
    // reading the verdict from the status would pass every case above
    // (RM-773, B70-2).
    [
      { resolved: true, decision: decision({ allowed: false, challenge: false, status: 200 }) },
      'Denied',
    ],
    [{ resolved: true, decision: decision({ allowed: true, status: 404 }) }, 'Allowed'],
    [
      { resolved: true, decision: decision({ allowed: false, challenge: true, status: 403 }) },
      'Challenged',
    ],
  ])('renders the server verdict without deriving its own (%#)', async (answer, words) => {
    page = await mount(PolicySimulator, {
      ...base,
      answer: { summary: 'decided', identity_groups: [], unsimulatable: [], ...answer },
    })

    expect(page.el.querySelector('[data-testid="verdict"]').textContent).toContain(words)
  })

  // RM-217: groups a directory no longer vouches for are shown as lapsed, as
  // the server says, beside the verdict that does not count them.
  it.each([
    [true, true],
    [false, false],
  ])('marks the groups lapsed only when the server does (%s)', async (lapsed, shown) => {
    page = await mount(PolicySimulator, {
      ...base,
      answer: {
        summary: 'decided',
        resolved: true,
        decision: decision({ allowed: false, established: 'authenticated' }),
        identity_label: 'Dana',
        identity_groups: ['engineering'],
        identity_groups_lapsed: lapsed,
        unsimulatable: [],
      },
    })

    const text = page.el.querySelector('[data-testid="answer"]').textContent
    expect(text).toContain('engineering')
    expect(text.includes('lapsed')).toBe(shown)
  })

  // SPEC 8.24.7: the agent row shows the server's state, filled with the two
  // exposure settings, and is absent when the server sends no agent view.
  it.each([
    [
      { state: 'unexposed', organisation_access: 'opt_in', project_exposure: 'inherit' },
      '[agent_unexposed]',
    ],
    [
      { state: 'denied', organisation_access: 'opt_out', project_exposure: 'inherit' },
      '[agent_denied]',
    ],
    [null, null],
  ])('shows the agent view the server sends (%#)', async (agent, words) => {
    page = await mount(PolicySimulator, {
      ...base,
      answer: {
        summary: 'decided',
        resolved: true,
        decision: decision({ allowed: false }),
        identity_groups: [],
        unsimulatable: [],
        agent,
      },
    })

    const row = page.el.querySelector('[data-testid="as-an-agent"]')
    if (words === null) {
      expect(row).toBeNull()
    } else {
      expect(row.textContent).toContain(words)
    }
  })
})
