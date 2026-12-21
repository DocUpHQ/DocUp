// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { createApp, h } from 'vue'
import { createInertiaApp, router } from '@inertiajs/vue3'
import UnsafeBanners from './Layouts/UnsafeBanners.vue'
import { startErrorReporting } from './error-reporting.js'
import { applyStoredTheme } from './theme.js'

// Before anything is drawn, so the first frame is already in the scheme the
// person chose (RM-323). `theme.js` says why the browser keeps it.
applyStoredTheme()

// SPEC 11.1: Inertia 3, Vue 3.5, Tailwind 4, Vite 8.
//
// Note on the baseline: SPEC 11.1 suggests the official Laravel Vue starter kit
// as the obvious starting point. The kit was pinned to Laravel ^12 and
// Inertia ^2, so this stack is wired explicitly against Laravel 13 / Inertia 3
// instead.
createInertiaApp({
  title: (title) => (title ? `${title} · DocUp` : 'DocUp'),

  resolve: (name) => {
    const pages = import.meta.glob('./Pages/**/*.vue', { eager: true })
    const page = pages[`./Pages/${name}.vue`]

    if (!page) {
      throw new Error(`Inertia page not found: ${name}`)
    }

    // 🛑 RM-58: the unsafe-mode banners are the default layout of every
    // page, so no page can be added without them. A page that declares
    // its own layout must render them itself.
    page.default.layout ??= UnsafeBanners

    return page
  },

  setup({ el, App, props, plugin }) {
    const app = createApp({ render: () => h(App, props) }).use(plugin)

    app.mount(el)

    // SPEC 15.1, RM-376: only when the operator set a browser DSN, and then
    // Sentry's SDK is fetched as a chunk of its own.
    startErrorReporting(app, props.initialPage, router)
  },

  // BRAND.md's blue, the colour of every other sign of activity.
  progress: { color: '#0b5cd5' },

  // 🛑 §8.14.16 (D1-02): the dashboard CSP admits no inline style
  // without the response's nonce, and Inertia injects a <style> for its
  // progress bar and error dialog. The layout carries the nonce on a meta
  // element; an absent one leaves Inertia as it was.
  nonce: document.querySelector('meta[property="csp-nonce"]')?.nonce || undefined,
})
