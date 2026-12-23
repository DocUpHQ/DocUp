// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { messages, resetInertia, router } from './inertia-stub.js'
import { mount, projectNav } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Builds } = await import('../../resources/js/Pages/Projects/Builds.vue')
const { default: Build } = await import('../../resources/js/Pages/Projects/Build.vue')

const t = messages({
  states: { published: 'Published', failed: 'Failed', queued: 'Queued', running: 'Running' },
  kind_names: { full: 'Whole site' },
  open_named: 'Build :id',
  build_title: 'Build :id',
  queue_position: 'Position :position in the queue',
  log_from: 'From line :line',
  log_omitted: 'Lines removed: :count',
  bytes: ':count bytes',
})

const project = { uuid: 'p-1', slug: 'guide', name: 'Guide' }
const HREF = '/o/acme/projects/guide/builds'

// Two builds made in the same millisecond: their identifiers begin alike.
const FIRST = '01a28a2e44d47353a420898654d6616d'
const SECOND = '01a28a2e44d4735399aa10b2c3d4e5f6'

const row = (id, extra = {}) => ({
  id,
  href: `${HREF}/${id}`,
  version: 'latest',
  state: 'published',
  queued_at: null,
  started_at: '2026-12-18T09:00:00.000000Z',
  finished_at: '2026-12-18T09:01:00.000000Z',
  queue_position: null,
  running: 0,
  estimated_wait_seconds: null,
  ...extra,
})

/*
 * RM-319 (§17 P48, D2). Every build of a project, and one build's own page.
 * Reading only: neither page changes anything.
 */
describe('Projects/Builds', () => {
  let view

  afterEach(() => view?.unmount())

  const render = (overrides = {}) =>
    mount(Builds, {
      nav: projectNav,
      project,
      builds: [row(FIRST), row(SECOND, { state: 'failed' })],
      pages: { current: 1, previous: null, next: null },
      t,
      ...overrides,
    })

  it('names each build by the end of its identifier, which is what tells two apart', async () => {
    view = await render()

    const links = [...view.el.querySelectorAll('tbody a')]

    expect(links.map((a) => a.textContent.trim())).toEqual(['54d6616d', 'c3d4e5f6'])
    expect(links.map((a) => a.getAttribute('href'))).toEqual([
      `${HREF}/${FIRST}`,
      `${HREF}/${SECOND}`,
    ])
    expect(links[0].getAttribute('aria-label')).toBe('Build 54d6616d')
  })

  it('says each build’s state in a word', async () => {
    view = await render()

    const states = [...view.el.querySelectorAll('[data-build-state]')]

    expect(states.map((badge) => badge.dataset.buildState)).toEqual(['published', 'failed'])
    expect(states.map((badge) => badge.textContent.trim())).toEqual(['Published', 'Failed'])
  })

  it('says where a queued build is in the queue, and that it has not started', async () => {
    view = await render({
      builds: [
        row(FIRST, { state: 'queued', queue_position: 3, started_at: null, finished_at: null }),
      ],
    })

    const cells = [...view.el.querySelectorAll('tbody td')].map((cell) => cell.textContent.trim())

    expect(cells[1]).toContain('Position 3 in the queue')
    expect(cells[2]).toBe('[not_yet]')
    expect(cells[3]).toBe('[not_yet]')
  })

  it('gives each time to the browser as a time, for it to show in the reader’s own zone', async () => {
    view = await render()

    const times = [...view.el.querySelectorAll('tbody tr:first-child time')]

    expect(times.map((time) => time.getAttribute('datetime'))).toEqual([
      '2026-12-18T09:00:00.000000Z',
      '2026-12-18T09:01:00.000000Z',
    ])
  })

  it('offers more pages only when there are more', async () => {
    view = await render()
    expect(view.el.querySelector('[data-build-pages]')).toBeNull()
    view.unmount()

    view = await render({
      pages: { current: 2, previous: `${HREF}?page=1`, next: `${HREF}?page=3` },
    })
    const pages = view.el.querySelector('[data-build-pages]')

    expect(pages.getAttribute('aria-label')).toBe('[pages_label]')
    expect([...pages.querySelectorAll('a')].map((a) => a.getAttribute('href'))).toEqual([
      `${HREF}?page=1`,
      `${HREF}?page=3`,
    ])
  })

  // RM-791 (B13-20): a request refused before a build began has no build to say why on.
  it('lists requests refused before a build began, each with its reason', async () => {
    view = await render()
    expect(view.el.querySelector('[data-refused-requests]')).toBeNull()
    view.unmount()

    view = await render({
      refused: [
        {
          id: 'aa11',
          version: 'latest',
          trigger: 'manual',
          at: '2026-12-18T09:00:00.000000Z',
          identifier: 'source.ref_not_found',
          message: 'The branch or tag this version builds does not exist in the repository.',
        },
      ],
    })

    const panel = view.el.querySelector('[data-refused-requests]')
    const item = panel.querySelector('[data-refused-request="aa11"]')

    expect(panel.textContent).toContain('[refused_intro]')
    expect(item.textContent).toContain('source.ref_not_found')
    expect(item.textContent).toContain('does not exist in the repository')
    expect(item.querySelector('time').getAttribute('datetime')).toBe('2026-12-18T09:00:00.000000Z')
  })

  it('says so when the project has never built', async () => {
    view = await render({ builds: [] })

    expect(view.el.textContent).toContain('[empty]')
    expect(view.el.querySelector('table')).toBeNull()
  })
})

describe('Projects/Build', () => {
  let view

  beforeEach(() => resetInertia())
  afterEach(() => view?.unmount())

  const log = (extra = {}) => ({
    from: 1,
    lines: [
      { seq: 1, at: 1, stream: 'out', text: 'Collecting pages' },
      { seq: 2, at: 2, stream: 'err', text: '<b>warning</b> & more' },
    ],
    next: null,
    omitted: null,
    capped: false,
    complete: true,
    ...extra,
  })

  const render = (build = {}, logExtra = {}) =>
    mount(Build, {
      nav: projectNav,
      project,
      build: {
        ...row(FIRST),
        kind: 'full',
        commit: null,
        exit_code: null,
        files: 3,
        bytes: 2048,
        cancel_requested_at: null,
        failure: null,
        ...build,
      },
      log: log(logExtra),
      builds_href: HREF,
      t,
    })

  const facts = () => view.el.querySelector('[data-testid="build-facts"]').textContent

  it('is named by the end of its identifier and shows the whole of it', async () => {
    view = await render()

    expect(view.el.querySelector('h1').textContent.trim()).toBe('Build 54d6616d')
    expect(view.el.querySelector('[data-build-id]').textContent.trim()).toBe(FIRST)
    expect(
      [...view.el.querySelectorAll('a')].some((a) => a.getAttribute('href') === HREF),
      'a way back to the list',
    ).toBe(true)
  })

  it('says what the build was, and leaves out what it has nothing to say about', async () => {
    view = await render()

    expect(facts()).toContain('Whole site')
    expect(facts()).toContain('2,048 bytes')
    // An uploaded build was never queued, has no commit and no exit code.
    expect(facts()).not.toContain('[queued]')
    expect(facts()).not.toContain('[commit]')
    expect(facts()).not.toContain('[exit_code]')
    view.unmount()

    view = await render({
      queued_at: '2026-12-18T08:59:00.000000Z',
      commit: 'abc123',
      exit_code: 0,
    })

    expect(facts()).toContain('[queued]')
    expect(facts()).toContain('abc123')
    // An exit code of nought is a fact, not an absence.
    expect(facts()).toContain('[exit_code]')
  })

  it('says why a failed build failed, with the identifier to quote', async () => {
    view = await render()
    expect(view.el.querySelector('[data-testid="build-failure"]')).toBeNull()
    view.unmount()

    view = await render({
      state: 'failed',
      failure: { identifier: 'build.timeout', message: 'The build ran out of time.' },
    })
    const failure = view.el.querySelector('[data-testid="build-failure"]')

    expect(failure.textContent).toContain('The build ran out of time.')
    expect(failure.textContent).toContain('build.timeout')
  })

  it('shows the log as text, in a box a keyboard can reach and scroll', async () => {
    view = await render()
    const box = view.el.querySelector('[data-log-lines]')

    expect(box.textContent).toBe('Collecting pages\n<b>warning</b> & more\n')
    // 🛑 A line is never parsed as markup.
    expect(box.querySelector('b')).toBeNull()
    expect(box.getAttribute('tabindex')).toBe('0')
    expect(box.getAttribute('role')).toBe('region')
    expect(box.getAttribute('aria-label')).toBe('[log_label]')
  })

  it('does not present a running build’s log as the whole of it', async () => {
    view = await render()
    expect(view.el.querySelector('[data-log-running]')).toBeNull()
    view.unmount()

    view = await render({ state: 'running', finished_at: null }, { complete: false })

    expect(view.el.querySelector('[data-log-running]').textContent).toContain('[log_running]')
  })

  it('reads the same page again, asking only for the build and its log', async () => {
    view = await render({ state: 'running' }, { complete: false })

    view.el.querySelector('[data-log-refresh]').click()

    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['build', 'log'] }))
  })

  it('leads to the next lines, and back to the first', async () => {
    view = await render()
    expect(view.el.querySelector('[data-log-more]')).toBeNull()
    expect(view.el.querySelector('[data-log-first]')).toBeNull()
    view.unmount()

    view = await render({}, { from: 2001, next: 4001, omitted: 12 })

    expect(view.el.querySelector('[data-log-more]').getAttribute('href')).toBe(
      `${HREF}/${FIRST}?from=4001`,
    )
    expect(view.el.querySelector('[data-log-first]').getAttribute('href')).toBe(`${HREF}/${FIRST}`)
    expect(view.el.textContent).toContain('From line 2001')
    expect(view.el.textContent).toContain('Lines removed: 12')
  })

  it('says so when the build wrote nothing, or was cut short, or was asked to stop', async () => {
    view = await render(
      { cancel_requested_at: '2026-12-18T09:00:30.000000Z' },
      { lines: [], capped: true },
    )

    expect(view.el.querySelector('[data-log-empty]').textContent).toContain('[log_empty]')
    expect(view.el.querySelector('[data-log-lines]')).toBeNull()
    expect(view.el.textContent).toContain('[log_capped]')
    expect(view.el.textContent).toContain('[cancel_requested]')
  })
})
