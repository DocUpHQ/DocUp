<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  🛑 RM-58 (D2-05): every active unsafe mode shows its banner on every
  dashboard page. `HandleInertiaRequests` only shares the banners, and a
  banner no page renders tells an operator running with, say, the sandbox
  acknowledged away nothing. This is the default layout of every page
  (resources/js/app.js), so a new page cannot forget it. It also puts the
  application shell (Layouts/AppShell.vue) round every signed-in page. On a
  page with no shell a banner is the first thing on it; inside the shell it is
  the first thing in the page column, beside the sidebar.

  The text is the server's, unchanged: `UnsafeMode::banner()` says what is
  true of the installation while the mode is on. It does not name the
  variable or how to turn it off; `docup:doctor` does, for the operator
  (`UnsafeMode::doctorDetail()`). They are in English on every page, so they
  are marked as English (WCAG 3.1.2).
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
    <!--
      RM-318, RM-323: the application shell, on every signed-in page but
      sign-in's own. The banners go to the shell, which puts them at the top
      of the page column: above the whole frame, their left end was under the
      sidebar.
    -->
    <AppShell>
      <template #banners>
        <div
          v-if="banners.length > 0"
          role="alert"
          lang="en"
          data-unsafe-banners
          class="bg-destructive text-destructive-foreground"
        >
          <p
            v-for="banner in banners"
            :key="banner"
            class="mx-auto max-w-5xl px-4 py-2 text-sm font-semibold"
          >
            {{ banner }}
          </p>
        </div>
      </template>
      <slot />
    </AppShell>
    <SessionWarning />
  </div>
</template>
