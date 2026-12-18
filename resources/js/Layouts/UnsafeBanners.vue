<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  🛑 RM-58 (D2-05): every active unsafe mode shows its banner on every
  dashboard page. `HandleInertiaRequests` only shares the banners, and a
  banner no page renders tells an operator running with, say, the sandbox
  acknowledged away nothing. This is the default layout of every page
  (resources/js/app.js), so a new page cannot forget it. It also puts the
  application shell (Layouts/AppShell.vue) round every signed-in page, below
  the banners, so a banner is the first thing on the page.

  The text is the server's, unchanged: `UnsafeMode::banner()` names the
  variable that turned the mode on and how to turn it off. They are in English
  on every page, so they are marked as English (WCAG 3.1.2).
-->
<script setup>
import { usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import AppShell from './AppShell.vue'
import SessionWarning from './SessionWarning.vue'

const page = usePage()
const banners = computed(() => page.props.unsafeBanners ?? [])
</script>

<template>
  <div>
    <div
      v-if="banners.length > 0"
      role="alert"
      lang="en"
      data-unsafe-banners
      class="bg-red-700 text-white"
    >
      <p
        v-for="banner in banners"
        :key="banner"
        class="mx-auto max-w-5xl px-4 py-2 text-sm font-semibold"
      >
        {{ banner }}
      </p>
    </div>
    <!-- RM-318: the application shell, on every signed-in page but sign-in's own. -->
    <AppShell><slot /></AppShell>
    <SessionWarning />
  </div>
</template>
