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
