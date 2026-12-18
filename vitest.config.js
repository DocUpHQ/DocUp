// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { fileURLToPath } from 'node:url'
import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

/*
 * Component tests for the dashboard pages that carry logic of their own
 * (RM-163 Q-16). jsdom is already a development dependency for the
 * chrome runtime's tests; the pages are mounted with Vue's own createApp, so
 * no component-testing library is needed.
 */
export default defineConfig({
  plugins: [vue()],
  // The alias laravel-vite-plugin gives the build, which the kit's components
  // import each other through (RM-323).
  resolve: { alias: { '@': fileURLToPath(new URL('./resources/js', import.meta.url)) } },
  test: {
    environment: 'jsdom',
    include: ['tests/Vue/**/*.test.js'],
  },
})
