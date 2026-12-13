// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

/*
 * Component tests for the dashboard pages that carry logic of their own
 * (Phase 42, RM-163 Q-16). jsdom is already a development dependency for the
 * chrome runtime's tests; the pages are mounted with Vue's own createApp, so
 * no component-testing library is needed.
 */
export default defineConfig({
  plugins: [vue()],
  test: {
    environment: 'jsdom',
    include: ['tests/Vue/**/*.test.js'],
  },
})
