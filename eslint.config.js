// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import js from '@eslint/js'
import pluginVue from 'eslint-plugin-vue'
import globals from 'globals'

/*
 * The front end's linter (Phase 42, RM-163 Q-16). Until now nothing checked
 * the dashboard's Vue pages or the chrome runtime before they shipped.
 *
 * Error prevention only: `flat/essential`, not `flat/recommended`. Layout is
 * Prettier's job, and two tools with opinions about one line break disagree
 * in CI for ever.
 */
export default [
  { ignores: ['public/**', 'vendor/**', 'node_modules/**', 'storage/**', 'bootstrap/**'] },
  js.configs.recommended,
  ...pluginVue.configs['flat/essential'],
  {
    files: ['resources/js/**/*.{js,vue}'],
    languageOptions: { globals: { ...globals.browser } },
  },
  {
    /*
     * Inertia resolves a page by its path, so `Projects/Show.vue` is named
     * `Show` by the route that renders it. The rule exists to keep a
     * component used as a tag from colliding with an HTML element, and a page
     * is never used as a tag.
     */
    files: ['resources/js/Pages/**/*.vue', 'resources/js/Layouts/**/*.vue'],
    rules: { 'vue/multi-word-component-names': 'off' },
  },
  {
    // Node-side scripts and tests: they drive jsdom or a browser, so both sets.
    files: ['tests/**/*.{js,mjs}', '*.config.js'],
    languageOptions: { globals: { ...globals.node, ...globals.browser } },
  },
]
