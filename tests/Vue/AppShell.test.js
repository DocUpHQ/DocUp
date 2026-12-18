// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import { mount } from './mount.js'

const state = vi.hoisted(() => ({ page: null }))

vi.mock('@inertiajs/vue3', () => ({
  Link: {
    props: { href: { type: String, default: '#' } },
    setup:
      (props, { slots }) =>
      () =>
        h('a', { href: props.href }, slots.default?.()),
  },
  usePage: () => state.page,
}))

const { default: AppShell } = await import('../../resources/js/Layouts/AppShell.vue')

const t = new Proxy(
  {},
  {
    get: (_, key) =>
      typeof key === 'string' && !key.startsWith('__v') && key !== 'then' && key !== 'toJSON'
        ? `[${key}]`
        : undefined,
    has: () => true,
  },
)

function shell(
  can = { repositories: false, audit_export: false },
  current = { slug: 'acme', name: 'Acme' },
) {
  return {
    user: { name: 'Ada Lovelace', email: 'ada@example.test' },
    organisations: [
      { slug: 'acme', name: 'Acme' },
      { slug: 'beta', name: 'Beta' },
    ],
    current,
    can,
    t,
  }
}

async function render(page) {
  state.page = page
  return mount(
    defineComponent({
      render: () =>
        h(AppShell, null, { default: () => h('main', { 'data-page': '' }, 'the page') }),
    }),
  )
}

/*
 * RM-318 (§17 P48): the shell round every signed-in page. Before it, no page
 * linked to the person's own account, and the owner of the first real
 * installation could not find where to change their password.
 */
describe('AppShell', () => {
  let view

  afterEach(() => view?.unmount())

  it('frames a signed-in page with navigation and a way to the account', async () => {
    view = await render({
      component: 'Projects/Index',
      url: '/o/acme/projects',
      props: { shell: shell() },
    })

    expect(view.el.querySelector('[data-shell]')).not.toBeNull()
    expect(view.el.querySelector('[data-page]')?.textContent).toBe('the page')

    const links = [...view.el.querySelectorAll('[data-shell-link]')].map((a) =>
      a.getAttribute('href'),
    )
    expect(links).toEqual(['/o/acme', '/o/acme/projects', '/dashboard'])

    view.el.querySelector('[data-shell-account]').click()
    await nextTick()
    expect(view.el.querySelector('a[href="/account"]')).not.toBeNull()
    expect(view.el.querySelector('[data-shell-sign-out]')).not.toBeNull()
  })

  it('marks the current page, and only it', async () => {
    view = await render({
      component: 'Projects/Show',
      url: '/o/acme/projects/guide',
      props: { shell: shell() },
    })

    const current = [...view.el.querySelectorAll('[aria-current="page"]')].map((a) =>
      a.getAttribute('href'),
    )
    expect(current).toEqual(['/o/acme/projects'])
  })

  it('offers only the doors the server says this person can open', async () => {
    view = await render({
      component: 'Projects/Index',
      url: '/o/acme/projects',
      props: { shell: shell({ repositories: true, audit_export: true }) },
    })

    const links = [...view.el.querySelectorAll('[data-shell-link]')].map((a) =>
      a.getAttribute('href'),
    )
    expect(links).toContain('/o/acme/repositories')
    expect(links).toContain('/installation/audit-export')
  })

  it('lists every organisation in the switcher', async () => {
    view = await render({
      component: 'Dashboard/Home',
      url: '/dashboard',
      props: { shell: shell(undefined, null) },
    })

    view.el.querySelector('[data-shell-switcher]').click()
    await nextTick()

    const targets = [...view.el.querySelectorAll('#shell-switcher a')].map((a) =>
      a.getAttribute('href'),
    )
    expect(targets).toEqual(['/o/acme', '/o/beta', '/dashboard'])
    // With no organisation chosen there is no organisation section.
    expect(view.el.querySelector('[data-shell-link="overview"]')).toBeNull()
  })

  it('leaves the sign-in pages bare', async () => {
    view = await render({
      component: 'Auth/TwoFactorChallenge',
      url: '/two-factor-challenge',
      props: { shell: shell() },
    })

    expect(view.el.querySelector('[data-shell]')).toBeNull()
    expect(view.el.querySelector('[data-page]')).not.toBeNull()
  })

  it('leaves a page bare when nobody is signed in', async () => {
    view = await render({ component: 'Projects/Index', url: '/', props: { shell: null } })

    expect(view.el.querySelector('[data-shell]')).toBeNull()
  })
})
