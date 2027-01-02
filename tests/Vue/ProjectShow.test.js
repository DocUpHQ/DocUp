// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, reactive } from 'vue'
import { mount, projectNav, settle } from './mount.js'

const post = vi.fn()
const put = vi.fn()
const patch = vi.fn()
const destroy = vi.fn()
let form

vi.mock('@inertiajs/vue3', () => ({
  Link: {
    props: { href: { type: String, default: '#' } },
    setup:
      (props, { slots }) =>
      () =>
        h('a', { href: props.href }, slots.default?.()),
  },
  Head: { render: () => null },
  router: { delete: (...args) => destroy(...args) },
  useForm: (fields) => {
    form = reactive({
      ...fields,
      errors: {},
      processing: false,
      post: (...args) => post(...args),
      patch: (...args) => patch(...args),
      transform(change) {
        return { put: (url, options) => put(url, change(fields), options) }
      },
      // RM-367: a form that sends itself, as the composition mode's does.
      put: (...args) => put(...args),
      reset: () => {},
    })
    return form
  },
}))

const { default: Show } = await import('../../resources/js/Pages/Projects/Show.vue')

/*
 * SPEC 8.12.20's break-glass control on the project page (RM-239). The page
 * offers it to installation owners, posts the reason to the route, shows a
 * refusal by its identifier, and lists the open windows with a way to close
 * each. It decides nothing: App\Access\BreakGlass does.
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

describe('Project page: break-glass', () => {
  let page

  beforeEach(() => {
    post.mockClear()
    put.mockClear()
    patch.mockClear()
    destroy.mockClear()
  })
  afterEach(() => page?.unmount())

  /*
   * The page's copy arrives as `t` (§9.5.2, RM-71). The messages these tests
   * read are given in full, so the placeholders are seen being filled. Every
   * other key answers with its own name in brackets.
   */
  const t = new Proxy(
    {
      break_glass_used: ':used of :max openings used this hour.',
      break_glass_open_by: 'Open, by :who, until :until: :reason',
      you: 'you',
      queue_position: 'position :position, :running running; starts in :wait',
      queue_position_unknown: 'position :position, :running running; the wait is not known',
      wait_minutes: 'about :minutes minutes',
      wait_one_minute: 'about a minute',
      levels: { public: 'everyone', members: 'members' },
      locked_row: ':name is open only to :level. It is shown in: :versions.',
      locked_elsewhere: 'Other projects: :count.',
      locked_open: 'Open :name to :level',
      locked_opened: ':name is open.',
      locked_taken_down: 'Taken down: :versions.',
      states: { failed: 'Failed' },
      level_names: {
        public: 'Public',
        authenticated: 'Signed in',
        members: 'Members',
        restricted: 'Restricted',
      },
      visibility_changed: 'Visibility changed to :level.',
      build_named: ':state: open the build of :version',
      about_field: 'About :field',
      min_access: 'Minimum access',
      composition_help: {
        version: 'Which version.',
        mounted_at: 'Where it appears.',
        source: 'Which folder.',
        min_access: 'The least access a reader needs.',
        base_url_mode: 'How links are written.',
      },
      composition_modes: { mount: 'Each on its own', single_pass: 'All together' },
      composition_mode_saved: 'Saved: :mode.',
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
    organisation: { slug: 'acme' },
    project: { slug: 'guide', name: 'Guide' },
    nav: projectNav,
    t,
  }

  const owner = (overrides = {}) => ({
    window_minutes: 15,
    min_reason: 40,
    max_reason: 500,
    max_per_hour: 3,
    opened_this_hour: 1,
    open: [],
    ...overrides,
  })

  // RM-345: each of the composition's five fields carries an explanation a
  // screen reader reads without the tooltip having to open.
  it('explains every composition field, to sight and to a screen reader', async () => {
    page = await mount(Show, {
      ...base,
      composition: [
        {
          version: 'latest',
          language: 'en',
          component: 'api',
          component_name: 'API reference',
          mount_path: 'api',
          source_path: 'docs',
          min_access: 'public',
          base_url_mode: 'relative',
          reuse_warning: null,
        },
      ],
    })

    const tips = [...page.el.querySelectorAll('[data-info-tip]')]
    expect(tips).toHaveLength(5)
    const access = tips.find((tip) => tip.getAttribute('aria-label') === 'About Minimum access')
    const described = document.getElementById(access.getAttribute('aria-describedby'))
    expect(described.textContent).toBe('The least access a reader needs.')
    expect(described.className).toContain('sr-only')
  })

  // RM-367: §8.7.12's mode, chosen on the project page.
  const composed = {
    ...base,
    composition: [
      {
        version: 'latest',
        language: 'en',
        component: 'api',
        component_name: 'API reference',
        mount_path: '',
        source_path: 'docs',
        min_access: 'public',
        base_url_mode: 'relative',
        reuse_warning: null,
      },
    ],
  }

  it('offers the composition mode only to somebody who may change it', async () => {
    page = await mount(Show, composed)
    expect(page.el.querySelector('[data-testid="composition-mode-form"]')).toBeNull()
    page.unmount()

    page = await mount(Show, { ...composed, mayChangeComposition: true })
    const select = page.el.querySelector('select[name="merge_policy"]')
    expect([...select.options].map((option) => [option.value, option.textContent.trim()])).toEqual([
      ['mount', 'Each on its own'],
      ['single_pass', 'All together'],
    ])
    expect(select.value).toBe('mount')
    const help = document.getElementById(select.getAttribute('aria-describedby'))
    expect(help.textContent).toContain('[composition_mode_help]')
  })

  it('sends a changed mode to the project route, and says what was saved', async () => {
    page = await mount(Show, { ...composed, mayChangeComposition: true })
    const save = page.el.querySelector(
      '[data-testid="composition-mode-form"] button[type="submit"]',
    )
    expect(save.disabled).toBe(true)

    const select = page.el.querySelector('select[name="merge_policy"]')
    select.value = 'single_pass'
    select.dispatchEvent(new Event('change'))
    await settle()
    save.click()
    await settle()

    expect(put).toHaveBeenCalledTimes(1)
    expect(put.mock.calls[0][0]).toBe('/o/acme/projects/guide/composition-mode')
    page.unmount()

    page = await mount(Show, { ...composed, compositionModeSaved: 'single_pass' })
    expect(page.el.querySelector('[data-testid="composition-mode-saved"]').textContent).toContain(
      'Saved: All together.',
    )
  })

  // RM-416: §8.5.10's opt-in for pull requests from forks.
  it('offers fork builds only to somebody who may change them, off by default', async () => {
    page = await mount(Show, base)
    expect(page.el.querySelector('[data-testid="fork-builds"]')).toBeNull()
    page.unmount()

    page = await mount(Show, { ...base, mayChangeComposition: true })
    expect(page.el.querySelector('[data-testid="fork-builds"]').textContent).toContain(
      '[fork_builds_intro]',
    )
    expect(page.el.querySelector('#fork-builds-enabled').getAttribute('aria-checked')).toBe('false')
  })

  it('sends the changed setting to the project route, and says what it now is', async () => {
    page = await mount(Show, { ...base, mayChangeComposition: true })
    const save = page.el.querySelector('[data-testid="fork-builds-form"] button[type="submit"]')
    expect(save.disabled).toBe(true)

    page.el.querySelector('#fork-builds-enabled').click()
    await settle()
    // Enabled only by a change to the form's own field, so a box bound to nothing fails here.
    expect(save.disabled).toBe(false)
    save.click()
    await settle()

    expect(put).toHaveBeenCalledTimes(1)
    expect(put.mock.calls[0][0]).toBe('/o/acme/projects/guide/fork-builds')
    page.unmount()

    page = await mount(Show, { ...base, mayChangeComposition: true, forkBuildsSaved: false })
    expect(page.el.querySelector('[data-testid="fork-builds-saved"]').textContent).toContain(
      '[fork_builds_off]',
    )
  })

  // RM-845: §8.5.22's opt-in for anonymous readers of build logs.
  it('offers public build logs to somebody who may, and says when the project is not public', async () => {
    page = await mount(Show, base)
    expect(page.el.querySelector('[data-testid="anonymous-build-logs"]')).toBeNull()
    page.unmount()

    const admin = { ...base, mayChangeComposition: true }
    page = await mount(Show, { ...admin, project: { ...base.project, visibility: 'public' } })
    expect(page.el.querySelector('[data-testid="anonymous-build-logs-not-public"]')).toBeNull()
    expect(
      page.el.querySelector('#anonymous-build-logs-enabled').getAttribute('aria-checked'),
    ).toBe('false')
    page.unmount()

    page = await mount(Show, { ...admin, project: { ...base.project, visibility: 'members' } })
    expect(
      page.el.querySelector('[data-testid="anonymous-build-logs-not-public"]').textContent,
    ).toContain('[anonymous_build_logs_not_public]')
  })

  it('sends the changed build-log setting to the project route', async () => {
    page = await mount(Show, {
      ...base,
      mayChangeComposition: true,
      project: { ...base.project, visibility: 'public' },
    })
    const save = page.el.querySelector(
      '[data-testid="anonymous-build-logs-form"] button[type="submit"]',
    )
    expect(save.disabled).toBe(true)

    page.el.querySelector('#anonymous-build-logs-enabled').click()
    await settle()
    expect(save.disabled).toBe(false)
    save.click()
    await settle()

    expect(put).toHaveBeenCalledTimes(1)
    expect(put.mock.calls[0][0]).toBe('/o/acme/projects/guide/anonymous-build-logs')
    page.unmount()

    page = await mount(Show, { ...base, mayChangeComposition: true, anonymousBuildLogsSaved: true })
    expect(
      page.el.querySelector('[data-testid="anonymous-build-logs-saved"]').textContent,
    ).toContain('[anonymous_build_logs_on]')
  })

  it('is not offered to somebody who is not an installation owner', async () => {
    page = await mount(Show, { ...base, breakGlass: null })

    expect(page.el.querySelector('[data-testid="break-glass"]')).toBeNull()
  })

  it('posts the reason to the project route', async () => {
    page = await mount(Show, { ...base, breakGlass: owner() })

    const reason = 'The search index is serving stale pages and I need to read them.'
    type(page.el.querySelector('#break-glass-reason'), reason)
    page.el.querySelector('[data-testid="break-glass-form"]').dispatchEvent(new Event('submit'))
    await settle()

    expect(post).toHaveBeenCalledTimes(1)
    expect(post.mock.calls[0][0]).toBe('/o/acme/projects/guide/break-glass')
    expect(form.reason).toBe(reason)
    expect(page.el.textContent).toContain('1 of 3 openings used this hour')
  })

  it('shows a refusal by its reason', async () => {
    page = await mount(Show, { ...base, breakGlass: owner() })

    form.errors = {
      reason: 'a second factor has not been proven in this session',
      refusal: 'break_glass.second_factor_not_proven',
    }
    await settle()

    const refusal = page.el.querySelector('[data-testid="break-glass-refusal"]').textContent
    expect(refusal).toContain('second factor')
    expect(refusal).toContain('break_glass.second_factor_not_proven')
  })

  it('lists an open window and closes it by its id', async () => {
    page = await mount(Show, {
      ...base,
      breakGlass: owner({
        open: [
          {
            uuid: '0193-aaaa',
            opened_by: 'Dana',
            mine: false,
            reason: 'Restoring the release notes after a bad publish.',
            opened_at: '2026-12-13T17:00:00+00:00',
            expires_at: '2026-12-13T17:15:00+00:00',
          },
        ],
      }),
    })

    const open = page.el.querySelector('[data-testid="break-glass-open"]').textContent
    expect(open).toContain('Open, by Dana, until')
    expect(open).toContain(': Restoring the release notes')

    page.el.querySelector('[data-testid="break-glass-close-0193-aaaa"]').click()
    await settle()

    expect(destroy).toHaveBeenCalledTimes(1)
    expect(destroy.mock.calls[0][0]).toBe('/o/acme/break-glass/0193-aaaa')
  })

  it('fills a queued build with its position and wait', async () => {
    const queued = (id, seconds) => ({
      id,
      version: 'latest',
      state: 'queued',
      queue_position: 2,
      running: 1,
      estimated_wait_seconds: seconds,
      started_at: null,
    })

    page = await mount(Show, {
      ...base,
      builds: [queued('b-1', 150), queued('b-2', 70), queued('b-3', 30), queued('b-4', null)],
    })

    const cell = (id) => page.el.querySelector(`[data-testid="queue-${id}"]`).textContent.trim()
    expect(cell('b-1')).toBe('position 2, 1 running; starts in about 3 minutes')
    expect(cell('b-2')).toBe('position 2, 1 running; starts in about a minute')
    expect(cell('b-3')).toBe('position 2, 1 running; starts in [wait_under_minute]')
    // RM-784 (B38-10): an unknown wait is its own sentence, not "starts in unknown…".
    expect(cell('b-4')).toBe('position 2, 1 running; the wait is not known')
  })

  // RM-319: each recent build leads to its own page, and the panel to all of
  // them, for somebody whose tabs include the builds page.
  it('leads from a recent build to its page, and to every build', async () => {
    const builds = [{ id: 'b-9', version: 'latest', state: 'failed', started_at: null }]
    const withBuilds = {
      ...projectNav,
      items: [
        ...projectNav.items,
        { key: 'builds', label: 'Builds', href: '/o/acme/projects/guide/builds', current: false },
      ],
    }

    page = await mount(Show, { ...base, builds })
    expect(page.el.querySelector('[data-build-link]')).toBeNull()
    page.unmount()

    page = await mount(Show, { ...base, nav: withBuilds, builds })
    const link = page.el.querySelector('[data-build-link="b-9"]')

    expect(link.getAttribute('href')).toBe('/o/acme/projects/guide/builds/b-9')
    // The name starts with the word the link shows (WCAG 2.5.3).
    expect(link.textContent.trim()).toBe('Failed')
    expect(link.getAttribute('aria-label')).toBe('Failed: open the build of latest')
    expect(
      [...page.el.querySelectorAll('a')].some(
        (a) =>
          a.getAttribute('href') === '/o/acme/projects/guide/builds' &&
          a.textContent.trim() === '[all_builds]',
      ),
    ).toBe(true)
  })

  /*
   * SPEC 8.7.7, RM-278: a component published while the project was private
   * still refuses readers after it is opened. App\Composition\LockedComponents
   * decides which; the page says so and offers the one level it was given.
   */
  const locked = {
    component: '0193-bbbb',
    key: 'guide',
    name: 'Handbook',
    min_access: 'members',
    opens_to: 'public',
    other_projects: 2,
    versions: [{ slug: 'latest' }, { slug: 'v1' }],
  }

  it('says which pages are still locked, what opening does, and opens them', async () => {
    page = await mount(Show, { ...base, locked: [locked], mayOpenComponents: true })

    const text = page.el.querySelector('[data-testid="locked-components"]').textContent
    expect(text).toContain('Handbook is open only to members. It is shown in: latest, v1.')
    expect(text).toContain('[locked_consequence]')
    expect(text).toContain('Other projects: 2.')

    const button = page.el.querySelector('[data-testid="open-guide"]')
    expect(button.textContent.trim()).toBe('Open Handbook to everyone')
    button.click()
    await settle()

    expect(put).toHaveBeenCalledTimes(1)
    expect(put.mock.calls[0][0]).toBe('/o/acme/projects/guide/components/0193-bbbb/min-access')
    expect(put.mock.calls[0][1]).toEqual({ min_access: 'public' })
  })

  it('offers no button to somebody who may not, and nothing when nothing is locked', async () => {
    page = await mount(Show, { ...base, locked: [locked] })
    expect(page.el.querySelector('[data-testid="open-guide"]')).toBeNull()
    expect(page.el.textContent).toContain('[locked_ask]')
    page.unmount()

    page = await mount(Show, { ...base })
    expect(page.el.querySelector('[data-testid="locked-components"]')).toBeNull()
  })

  it('says which versions opening a component took down', async () => {
    page = await mount(Show, { ...base, opened: { name: 'Handbook', versions: ['latest'] } })

    const status = page.el.querySelector('[data-testid="component-opened"]')
    expect(status.getAttribute('role')).toBe('status')
    expect(status.textContent).toContain('Handbook is open.')
    expect(status.textContent).toContain('Taken down: latest.')
  })

  // RM-368: the project's visibility is changed here, as the create form promises.
  it('offers the visibility control only to somebody who may change it', async () => {
    page = await mount(Show, { ...base, project: { ...base.project, visibility: 'members' } })
    expect(page.el.querySelector('[data-testid="visibility-form"]')).toBeNull()
    page.unmount()

    page = await mount(Show, {
      ...base,
      project: { ...base.project, visibility: 'members' },
      mayChangeVisibility: true,
    })
    const select = page.el.querySelector(
      '[data-testid="visibility-form"] select[name="visibility"]',
    )
    expect([...select.options].map((option) => option.value)).toEqual([
      'public',
      'authenticated',
      'members',
      'restricted',
    ])
    expect(select.value).toBe('members')
    const help = document.getElementById(select.getAttribute('aria-describedby'))
    expect(help.textContent).toContain('[change_visibility_help]')
  })

  it('sends a changed visibility to the project route, and not an unchanged one', async () => {
    page = await mount(Show, {
      ...base,
      project: { ...base.project, visibility: 'members' },
      mayChangeVisibility: true,
    })
    const save = page.el.querySelector('[data-testid="visibility-form"] button[type="submit"]')
    expect(save.disabled).toBe(true)

    const select = page.el.querySelector(
      '[data-testid="visibility-form"] select[name="visibility"]',
    )
    select.value = 'public'
    select.dispatchEvent(new Event('change'))
    await settle()
    expect(save.disabled).toBe(false)

    save.click()
    await settle()

    expect(patch).toHaveBeenCalledTimes(1)
    expect(patch.mock.calls[0][0]).toBe('/o/acme/projects/guide/visibility')
  })

  it('says what the visibility was changed to', async () => {
    page = await mount(Show, { ...base, visibilityChanged: 'public' })

    expect(page.el.querySelector('[data-testid="visibility-changed"]').textContent).toContain(
      'Visibility changed to Public.',
    )
  })
})
