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
    /*
     * Read only by `npm run test:vue:coverage`, which CI's coverage workflow
     * runs for Codecov. The plain `vitest run` collects nothing, so the
     * suite every pull request runs is no slower for it. Everything under
     * resources/js is counted, including files no test imports, so a page
     * with no test shows as uncovered rather than vanishing from the total.
     *
     * Except the chrome runtime: tests/Js runs it as script text inside
     * jsdom, where no coverage tool can attribute a line to the file, so it
     * would read 0% while being one of the most tested files in the tree.
     * It is left out rather than reported falsely.
     */
    coverage: {
      provider: 'v8',
      include: ['resources/js/**/*.{js,vue}'],
      exclude: ['resources/js/chrome/**'],
      reporter: ['text-summary', 'lcov'],
      reportsDirectory: 'coverage/js',
    },
  },
})
