// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { kitEnvironment, mount, openMenu, settle } from './mount.js'

const state = vi.hoisted(() => ({ page: null, visits: [] }))

vi.mock('@inertiajs/vue3', () => ({
  Link: {
    props: { href: { type: String, default: '#' } },
    setup:
      (props, { slots }) =>
      () =>
        h('a', { href: props.href }, slots.default?.()),
  },
  usePage: () => state.page,
  router: { get: (...args) => state.visits.push(args) },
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
  can = {
    repositories: false,
    members: false,
    domains: false,
    teams: false,
    webhooks: false,
    tokens: false,
    audit: false,
    audit_export: false,
    installation_organisations: false,
    health: false,
  },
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

  beforeAll(kitEnvironment)
  afterEach(() => {
    view?.unmount()
    window.localStorage.clear()
    delete document.documentElement.dataset.theme
  })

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

    // The kit draws an open menu at the end of `<body>`, outside the page.
    await openMenu(view.el.querySelector('[data-shell-account]'))
    const menu = document.body.querySelector('[data-shell-account-menu]')
    expect(menu.querySelector('a[href="/account"]')).not.toBeNull()
    expect(menu.querySelector('[data-shell-sign-out]')).not.toBeNull()
  })

  // RM-695: on a phone the menu is a drawer; it can be closed with a button,
  // and following a link in it closes it.
  it('closes the phone drawer when a link is followed, and offers a close button', async () => {
    const wide = window.matchMedia
    window.matchMedia = (query) => ({
      matches: query.includes('max-width'),
      media: query,
      addEventListener() {},
      removeEventListener() {},
      addListener() {},
      removeListener() {},
    })

    try {
      view = await render({
        component: 'Projects/Index',
        url: '/o/acme/projects',
        props: { shell: shell() },
      })

      view.el.querySelector('[data-shell-collapse]').click()
      await settle()

      const drawer = () => document.body.querySelector('[data-mobile="true"]')
      expect(drawer(), 'the menu did not open as a drawer').not.toBeNull()

      const close = [...drawer().querySelectorAll('button')].find((button) =>
        button.textContent.includes(shell().t.close_menu ?? '[close_menu]'),
      )
      expect(close, 'the drawer has no close button').toBeDefined()
      // jsdom applies no CSS, so the kit's hiding class is asserted absent.
      expect(drawer().className).not.toContain('[&>button]:hidden')

      drawer().querySelector('a[href="/o/acme/projects"]').click()
      await settle()
      await settle()

      expect(drawer(), 'the drawer stayed open over the page the link opened').toBeNull()
    } finally {
      window.matchMedia = wide
    }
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

  // RM-319: creating a project is part of Projects, though its address is not
  // under `/projects/`, where it would shadow a project named `new`.
  it('marks Projects while a project is being created', async () => {
    view = await render({
      component: 'Projects/Create',
      url: '/o/acme/new-project',
      props: { shell: shell() },
    })

    const current = [...view.el.querySelectorAll('[aria-current="page"]')].map((a) =>
      a.getAttribute('href'),
    )
    expect(current).toEqual(['/o/acme/projects'])
  })

  // RM-325: the search box searches the organisation the person is in, and
  // is not drawn when there is none to search.
  it('searches the organisation the person is in, from the top bar', async () => {
    state.visits = []
    view = await render({
      component: 'Projects/Index',
      url: '/o/acme/projects',
      props: { shell: shell() },
    })

    const form = view.el.querySelector('form[data-shell-search]')
    expect(form.getAttribute('role')).toBe('search')
    expect(form.getAttribute('action')).toBe('/o/acme/search')

    const input = form.querySelector('input[type="search"]')
    expect(view.el.querySelector(`label[for="${input.id}"]`).textContent).toBe('[search_label]')
    expect(form.querySelector('button[type="submit"]').getAttribute('aria-label')).toBe('[search]')

    input.value = '  handbook '
    input.dispatchEvent(new Event('input'))
    await settle()
    form.dispatchEvent(new Event('submit', { cancelable: true }))

    expect(state.visits).toEqual([['/o/acme/search', { q: 'handbook' }]])
  })

  it('draws no search box when no organisation is chosen', async () => {
    view = await render({
      component: 'Account/Show',
      url: '/account',
      props: { shell: shell(undefined, null) },
    })

    expect(view.el.querySelector('[data-shell-search]')).toBeNull()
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
    expect(links).not.toContain('/o/acme/tokens')
  })

  // RM-321: the owner's installation section opens the page that lists every
  // organisation and creates them, and the health page; anybody else's opens
  // their own organisations.
  it('gives the owner the installation pages', async () => {
    view = await render({
      component: 'Installation/Health',
      url: '/installation/health',
      props: { shell: shell({ installation_organisations: true, health: true }) },
    })

    expect(view.el.querySelector('[data-shell-link="organisations"]').getAttribute('href')).toBe(
      '/installation/organisations',
    )
    const health = view.el.querySelector('[data-shell-link="health"]')
    expect(health.getAttribute('href')).toBe('/installation/health')
    expect(health.getAttribute('aria-current')).toBe('page')
  })

  it('gives anybody else their own organisations and no health page', async () => {
    view = await render({
      component: 'Dashboard/Home',
      url: '/dashboard',
      props: { shell: shell(undefined, null) },
    })

    expect(view.el.querySelector('[data-shell-link="organisations"]').getAttribute('href')).toBe(
      '/dashboard',
    )
    expect(view.el.querySelector('[data-shell-link="health"]')).toBeNull()
  })

  // RM-320: a project administrator holds `token.mint` and not the
  // repositories capability, so the group is drawn for the one link.
  it('offers API tokens on their own when that is the only door', async () => {
    view = await render({
      component: 'Organisations/ApiTokens',
      url: '/o/acme/tokens',
      props: { shell: shell({ repositories: false, tokens: true, audit_export: false }) },
    })

    const link = view.el.querySelector('[data-shell-link="tokens"]')
    expect(link.getAttribute('href')).toBe('/o/acme/tokens')
    expect(link.getAttribute('aria-current')).toBe('page')
    expect(view.el.querySelector('[data-shell-link="repositories"]')).toBeNull()
  })

  it('lists every organisation in the switcher', async () => {
    view = await render({
      component: 'Dashboard/Home',
      url: '/dashboard',
      props: { shell: shell(undefined, null) },
    })

    await openMenu(view.el.querySelector('[data-shell-switcher]'))

    const targets = [...document.body.querySelectorAll('[data-shell-switcher-menu] a')].map((a) =>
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

  /*
   * RM-323: confirming a password and setting up two-step sign-in are pages a
   * signed-in person reaches from the dashboard, so they keep its frame. The
   * maintainer landed on the second from the account page and found a bare
   * page with no way back.
   */
  it.each(['Auth/ConfirmPassword', 'Auth/TwoFactorEnrol'])(
    'frames %s, which somebody signed in reaches from the dashboard',
    async (component) => {
      view = await render({ component, url: '/account/two-factor', props: { shell: shell() } })

      expect(view.el.querySelector('[data-shell]')).not.toBeNull()
      expect(view.el.querySelector('[data-shell-account]')).not.toBeNull()
    },
  )

  // 🛑 Every other sign-in page stays bare: the challenge must offer no way round itself.
  it.each(['Auth/Login', 'Auth/ForgotPassword', 'Auth/ResetPassword', 'Auth/AcceptInvitation'])(
    'leaves %s bare',
    async (component) => {
      view = await render({ component, url: '/login', props: { shell: shell() } })

      expect(view.el.querySelector('[data-shell]')).toBeNull()
    },
  )

  it('lets the person choose light or dark, and remembers it', async () => {
    view = await render({
      component: 'Projects/Index',
      url: '/o/acme/projects',
      props: { shell: shell() },
    })

    await openMenu(view.el.querySelector('[data-shell-theme]'))
    const choices = [
      ...document.body.querySelectorAll('[data-shell-theme-menu] [role="menuitemradio"]'),
    ]
    expect(choices.map((item) => item.textContent.trim())).toEqual([
      '[theme_system]',
      '[theme_light]',
      '[theme_dark]',
    ])
    expect(choices[0].getAttribute('aria-checked')).toBe('true')

    choices[2].dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, key: 'Enter' }))
    await settle()

    expect(document.documentElement.dataset.theme).toBe('dark')
    expect(window.localStorage.getItem('docup.theme')).toBe('dark')
  })

  it('folds the sidebar to icons and remembers that it was folded', async () => {
    view = await render({
      component: 'Projects/Index',
      url: '/o/acme/projects',
      props: { shell: shell() },
    })
    const sidebar = () => view.el.querySelector('[data-shell-sidebar]').closest('[data-state]')
    expect(sidebar().getAttribute('data-state')).toBe('expanded')

    const toggle = view.el.querySelector('[data-shell-collapse]')
    expect(toggle.getAttribute('aria-label')).toBe('[collapse]')
    toggle.click()
    await settle()

    expect(sidebar().getAttribute('data-state')).toBe('collapsed')
    expect(view.el.querySelector('[data-shell-collapse]').getAttribute('aria-label')).toBe(
      '[expand]',
    )
    expect(window.localStorage.getItem('docup.sidebar.collapsed')).toBe('1')
  })

  // Folded, a link is an icon; its name must still be there for a screen reader.
  it('keeps every link named when the sidebar is folded to icons', async () => {
    window.localStorage.setItem('docup.sidebar.collapsed', '1')
    view = await render({
      component: 'Projects/Index',
      url: '/o/acme/projects',
      props: { shell: shell() },
    })

    for (const link of view.el.querySelectorAll('[data-shell-link]')) {
      expect(link.textContent.trim(), link.getAttribute('href')).not.toBe('')
    }
  })

  /*
   * 🛑 RM-58: an unsafe mode is said on every dashboard page. The sidebar is
   * fixed to the edge of the window, so the banner goes in the page column,
   * where none of it is under the sidebar.
   */
  it('puts the unsafe-mode banners in the page column, above the top bar', async () => {
    state.page = { component: 'Projects/Index', url: '/', props: { shell: shell() } }
    view = await mount(
      defineComponent({
        render: () =>
          h(AppShell, null, {
            banners: () => h('div', { 'data-unsafe': '' }, 'unsafe'),
            default: () => h('main', 'the page'),
          }),
      }),
    )

    const banner = view.el.querySelector('[data-unsafe]')
    const column = banner.parentElement
    expect(column.querySelector('header')).not.toBeNull()
    expect(column.querySelector('[data-shell-sidebar]')).toBeNull()
    expect(
      banner.compareDocumentPosition(column.querySelector('header')) &
        Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy()
  })

  it('still shows the banners on a page with no frame', async () => {
    state.page = { component: 'Auth/Login', url: '/login', props: { shell: null } }
    view = await mount(
      defineComponent({
        render: () =>
          h(AppShell, null, {
            banners: () => h('div', { 'data-unsafe': '' }, 'unsafe'),
            default: () => h('main', 'the page'),
          }),
      }),
    )

    expect(view.el.querySelector('[data-unsafe]')).not.toBeNull()
  })

  // WCAG 2.4.1: the first stop on the page skips the navigation.
  it('offers a way past the navigation as the first link', async () => {
    view = await render({
      component: 'Projects/Index',
      url: '/o/acme/projects',
      props: { shell: shell() },
    })

    const first = view.el.querySelector('a')
    expect(first.getAttribute('href')).toBe('#content')
    expect(view.el.querySelector('#content [data-page]')).not.toBeNull()
  })

  it('leaves a page bare when nobody is signed in', async () => {
    view = await render({ component: 'Projects/Index', url: '/', props: { shell: null } })

    expect(view.el.querySelector('[data-shell]')).toBeNull()
  })
})
