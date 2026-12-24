// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { createApp, nextTick } from 'vue'

/**
 * Mount a page into jsdom with Vue's own createApp, and return its root
 * element and an unmount function. Enough for a page test; no component
 * testing library is needed for that (RM-163).
 */
export async function mount(component, props = {}) {
  const el = document.createElement('div')
  document.body.appendChild(el)

  const app = createApp(component, props)
  app.mount(el)
  await nextTick()

  return {
    el,
    unmount() {
      app.unmount()
      el.remove()
    },
  }
}

/** Let pending promises and the re-render they cause settle. */
export async function settle() {
  for (let i = 0; i < 5; i++) {
    await new Promise((resolve) => setTimeout(resolve, 0))
    await nextTick()
  }
}

/** The links between a project's pages, as App\Projects\ProjectNavigation sends them. */
export const projectNav = {
  label: 'Project settings',
  // RM-751: the breadcrumb and the project header, which every project page draws.
  trail: { label: 'Breadcrumb', projects: 'Projects', projects_href: '/o/acme/projects' },
  project: {
    name: 'Guide',
    visibility: { level: 'members', label: 'Members' },
    default_version: { label: 'Default version', slug: 'latest' },
  },
  items: [
    { key: 'project', label: 'Guide', href: '/o/acme/projects/guide', current: false },
    { key: 'access', label: 'Access', href: '/o/acme/projects/guide/access', current: true },
  ],
}

/** jsdom has no modal dialogs, so the two methods are stood in for. */
export function modalDialogs() {
  HTMLDialogElement.prototype.showModal = function () {
    this.open = true
  }
  HTMLDialogElement.prototype.close = function () {
    this.open = false
    this.dispatchEvent(new Event('close'))
  }
}

/*
 * What the component kit's menus and dialogs need that jsdom does not have
 * (RM-323). They measure themselves to find where to open, and jsdom lays
 * nothing out, so each of these stands in with an answer of "nothing".
 */
export function kitEnvironment() {
  globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
  }
  Element.prototype.hasPointerCapture ??= () => false
  Element.prototype.releasePointerCapture ??= () => {}
  Element.prototype.scrollIntoView ??= () => {}
}

/**
 * Open one of the kit's menus the way a keyboard does, with Enter. A pointer
 * opens it too, on pointer-down, but jsdom has no PointerEvent to send; and
 * the keyboard is the route that must never break (WCAG 2.1.1).
 */
export async function openMenu(trigger) {
  trigger.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, key: 'Enter' }))
  await settle()
}

/**
 * The alert dialog that is open, or null. The kit moves it to the end of
 * `<body>`, outside the page, so it is looked for in the whole document.
 */
export function alertDialog() {
  return document.body.querySelector('[role="alertdialog"]')
}
