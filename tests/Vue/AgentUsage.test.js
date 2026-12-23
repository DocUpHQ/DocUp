// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { h } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import { mount } from './mount.js'

vi.mock('@inertiajs/vue3', () => ({
  Head: { render: () => null },
  Link: {
    render() {
      return h('a', this.$attrs, this.$slots.default?.())
    },
  },
}))

const { default: AgentUsage } =
  await import('../../resources/js/Pages/Organisations/AgentUsage.vue')

const named = {
  without_client: { reader_token: 'An access token', anonymous: 'No sign-in' },
  unnamed: { user: 'No longer here', anonymous: 'No sign-in' },
  tools: { search: 'Search' },
}
const t = new Proxy(named, { get: (known, key) => known[key] ?? `[${String(key)}]` })
const sums = { calls: 2, results: 3, bytes: 1500, refusals: 1 }

async function show(usage = {}) {
  return mount(AgentUsage, {
    t,
    organisation: { slug: 'acme', name: 'Acme' },
    usage: {
      window: {
        days: 7,
        from: '2026-12-15',
        to: '2026-12-21',
        options: [7, 28],
        retention_days: 90,
      },
      totals: sums,
      days: [{ day: '2026-12-21', ...sums }],
      clients: [
        { client: 'Example Agent', host: 'agent.example.com', via: 'application', ...sums },
        { client: null, host: null, via: 'anonymous', ...sums },
      ],
      readers: [{ reader: null, kind: 'user', ...sums }],
      projects: [{ slug: null, name: null, ...sums }],
      tools: [{ tool: 'search', ...sums }],
      limits: { per_principal: 120, per_client: 1200, anonymous: 60 },
      ...usage,
    },
  })
}

const part = (page, id) => page.el.querySelector(`[data-testid="${id}"]`)

describe('An organisation’s agent usage page (SPEC 8.24.14)', () => {
  it('names an application with its host, and says so when there is none', async () => {
    const clients = part(await show(), 'usage-clients').textContent

    expect(clients).toContain('Example Agent')
    expect(clients).toContain('agent.example.com')
    expect(clients).toContain('No sign-in')
  })

  it('never shows a blank for a person, project or tool it cannot name', async () => {
    const page = await show()

    expect(part(page, 'usage-readers').textContent).toContain('No longer here')
    expect(part(page, 'usage-projects').textContent).toContain('[no_project]')
    expect(part(page, 'usage-tools').textContent).toContain('Search')
  })

  it('writes sizes in units a person reads', async () => {
    expect(part(await show(), 'total-bytes').textContent.trim()).toMatch(/^1[.,]5 kB$/)
    expect(
      part(await show({ totals: { ...sums, bytes: 999 } }), 'total-bytes').textContent.trim(),
    ).toBe('999 B')
  })

  it('says nothing was read instead of showing empty tables', async () => {
    const page = await show({ totals: { calls: 0, results: 0, bytes: 0, refusals: 0 } })

    expect(part(page, 'no-usage').textContent).toContain('[none]')
    expect(part(page, 'usage-clients')).toBeNull()
  })
})
