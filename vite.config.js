// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { defineConfig } from 'vite'
import laravel from 'laravel-vite-plugin'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'

export default defineConfig({
  plugins: [
    laravel({
      /*
       * The dashboard's entries only. `resources/css/chrome.css` is not
       * one: nothing loaded the bundle it built. The reader's chrome
       * carries its own stylesheet in `resources/js/chrome/docup.js`,
       * and the §8.14.14 reference page reads chrome.css as it is
       * (RM-784, B39-18).
       */
      input: ['resources/css/app.css', 'resources/js/app.js'],
      refresh: true,
    }),
    vue({
      template: { transformAssetUrls: { base: null, includeAbsolute: false } },
    }),
    tailwindcss(),
  ],
})
