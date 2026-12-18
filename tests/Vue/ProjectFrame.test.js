// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { mount } from './mount.js'

vi.mock('@inertiajs/vue3', () => ({
  Link: {
    props: { href: { type: String, default: '#' } },
    setup:
      (props, { slots }) =>
      () =>
        h('a', { href: props.href }, slots.default?.()),
  },
}))

const { default: ProjectFrame } = await import('../../resources/js/Components/ProjectFrame.vue')

/*
 * RM-323 (§17 P48): the header every project page shares. The maintainer's
 * review found the pages of a project joined by a row of plain text links;
 * this is the row's replacement, and the breadcrumb back to the list.
 *
 * `nav` is what App\Projects\ProjectNavigation sends, and it has already
 * left out every page this person cannot open.
 */
describe('ProjectFrame', () => {
  let view

  afterEach(() => view?.unmount())

  const nav = (current, project) => ({
    label: 'Project pages',
    trail: { label: 'You are here', projects: 'Projects', projects_href: '/o/acme/projects' },
    project,
    items: [
      { key: 'project', label: 'Overview', href: '/o/acme/projects/guide' },
      { key: 'access', label: 'Access', href: '/o/acme/projects/guide/access' },
      { key: 'theme', label: 'Theme', href: '/o/acme/projects/guide/theme' },
    ].map((item) => ({ ...item, current: item.key === current })),
  })

  const guide = {
    name: 'Guide',
    visibility: { level: 'restricted', label: 'Restricted' },
    default_version: { label: 'Default version', slug: 'latest' },
  }

  it('offers each page as a tab and marks the one the person is on', async () => {
    view = await mount(ProjectFrame, { nav: nav('access', guide) })

    const tabs = view.el.querySelector('nav[data-project-tabs]')
    expect(tabs.getAttribute('aria-label')).toBe('Project pages')
    expect([...tabs.querySelectorAll('a')].map((a) => a.textContent.trim())).toEqual([
      'Overview',
      'Access',
      'Theme',
    ])

    const current = [...tabs.querySelectorAll('[aria-current="page"]')]
    expect(current.map((a) => a.getAttribute('href'))).toEqual(['/o/acme/projects/guide/access'])
  })

  // RM-319: every tab the server can send has a picture beside its name, and
  // the picture is decoration: the name is what a screen reader is given.
  it('draws an icon beside every tab, hidden from a screen reader', async () => {
    const keys = [
      'project',
      'versions',
      'builds',
      'domains',
      'access',
      'search',
      'policy-simulator',
      'analytics',
      'theme',
      'reader-chrome',
    ]

    view = await mount(ProjectFrame, {
      nav: {
        label: 'Project pages',
        items: keys.map((key) => ({ key, label: key, href: `/o/acme/projects/guide/${key}` })),
      },
    })

    const tabs = [...view.el.querySelectorAll('nav[data-project-tabs] a')]

    expect(tabs).toHaveLength(keys.length)
    for (const tab of tabs) {
      const icons = tab.querySelectorAll('svg')

      expect(icons, tab.textContent.trim()).toHaveLength(1)
      expect(icons[0].getAttribute('aria-hidden')).toBe('true')
    }
  })

  it('leads back to the list of projects, and to the project from a page under it', async () => {
    view = await mount(ProjectFrame, { nav: nav('access', guide) })

    const trail = view.el.querySelector('nav[aria-label="You are here"]')
    expect([...trail.querySelectorAll('a')].map((a) => a.getAttribute('href'))).toEqual([
      '/o/acme/projects',
      '/o/acme/projects/guide',
    ])
    expect(trail.querySelector('[aria-current="page"]').textContent.trim()).toBe('Access')
  })

  it('ends the trail at the project on its own page', async () => {
    view = await mount(ProjectFrame, { nav: nav('project', guide) })

    const trail = view.el.querySelector('nav[aria-label="You are here"]')
    expect(trail.querySelectorAll('a')).toHaveLength(1)
    expect(trail.querySelector('[aria-current="page"]').textContent.trim()).toBe('Guide')
  })

  it('says what the project is called, who can read it and which version is the default', async () => {
    view = await mount(ProjectFrame, { nav: nav('project', guide) })

    expect(view.el.querySelector('[data-project-name]').textContent.trim()).toBe('Guide')
    // In words, with an icon beside them and never instead (WCAG 1.4.1).
    const visibility = view.el.querySelector('[data-project-visibility]')
    expect(visibility.textContent.trim()).toBe('Restricted')
    expect(visibility.querySelector('svg').getAttribute('aria-hidden')).toBe('true')
    expect(view.el.textContent).toContain('latest')
  })

  /*
   * 🛑 The server sends visibility and the default version only to somebody
   * who may view the project (§12). The header draws what it is given and
   * invents nothing for what is absent.
   */
  it('shows only the name to somebody who was sent only the name', async () => {
    view = await mount(ProjectFrame, { nav: nav('theme', { name: 'Guide' }) })

    expect(view.el.querySelector('[data-project-name]').textContent.trim()).toBe('Guide')
    expect(view.el.querySelector('[data-project-visibility]')).toBeNull()
    expect(view.el.textContent).not.toContain('latest')
  })

  // The monogram repeats the name beside it, so a screen reader skips it.
  it('hides the monogram from a screen reader', async () => {
    view = await mount(ProjectFrame, { nav: nav('project', guide) })

    const monogram = [...view.el.querySelectorAll('[aria-hidden="true"]')].find(
      (el) => el.textContent.trim() === 'G',
    )
    expect(monogram).toBeDefined()
  })
})
