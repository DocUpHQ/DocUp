<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The dashboard's application shell (RM-318, rebuilt on the component kit by
  RM-323; §17 P48): a sidebar that folds to icons, a top bar with the
  organisation switcher, the appearance menu and the account menu, and the
  page.

  🛑 Why it was rebuilt. The first shell drew every control by hand, and the
  maintainer's review found what that costs: the line under the logo did not
  meet the line under the top bar, and no two pages agreed on a button. The
  sidebar, the menus and the buttons are now the kit's
  (`resources/js/Components/ui`), in DocUp's colours (`resources/css/kit.css`).

  - **Where it shows.** Signed in, on every page but the way in (`Auth/*`,
    less the two pages named below). Those pages run before there is anyone
    to show a menu to, and the two-factor challenge must not offer a way
    round itself.
  - **What it offers.** Only links whose routes the person can open: the
    server decides `shell.can` with the same capabilities the routes check,
    so the menu never shows a door that answers 403.
  - **Landmarks.** The page keeps its own `<main>`. The shell adds a banner, a
    navigation and a skip link, so there is still one `main` (WCAG 1.3.1).
  - 🛑 **One line across the top.** The logo's strip and the top bar are both
    `h-16` with the same bottom border, so the two meet. `ShellSidebar` and
    `ShellTopBar` each say so beside the class.
  - 🛑 **The unsafe-mode banners go in the page column** (RM-58). The sidebar
    is fixed to the viewport's edge, so a banner above the whole frame had its
    left end under the sidebar. In the column it is the first thing beside
    the sidebar and none of it is covered.
  - 🛑 **The page column can shrink** (`min-w-0`). A flex item will not go
    below its widest unbreakable content otherwise, and a page with a long
    address or a wide table widened the whole page at 320px (WCAG 1.4.10).
-->
<script setup>
import { usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import { SidebarInset, SidebarProvider } from '@/Components/ui/sidebar'
import ShellSidebar from './ShellSidebar.vue'
import ShellTopBar from './ShellTopBar.vue'

const page = usePage()
const shell = computed(() => page.props.shell ?? null)
/*
 * The sign-in family's pages that somebody signed in can still reach, and
 * that belong inside the dashboard: confirming a password before something
 * sensitive, and setting up two-step sign-in from the account page. The rest
 * of `Auth/*` is the way in, and has `CredentialFrame` round it instead.
 */
const FRAMED_AUTH_PAGES = ['Auth/ConfirmPassword', 'Auth/TwoFactorEnrol']

const framed = computed(() => {
  const component = String(page.component ?? '')

  return (
    shell.value !== null &&
    (!component.startsWith('Auth/') || FRAMED_AUTH_PAGES.includes(component))
  )
})
</script>

<template>
  <template v-if="!framed">
    <slot name="banners" />
    <slot />
  </template>

  <SidebarProvider v-else class="bg-background text-foreground" data-shell>
    <!--
      Its padding comes with the focus. With it always on, the hidden link was
      a 32 by 16 pixel target lying over the logo (WCAG 2.5.8).
    -->
    <a
      href="#content"
      class="bg-card text-foreground sr-only rounded-md font-semibold shadow-md focus:not-sr-only focus:absolute focus:top-3 focus:left-3 focus:z-50 focus:px-4 focus:py-2"
    >
      {{ shell.t.skip }}
    </a>

    <ShellSidebar :shell="shell" :url="String(page.url ?? '')" />

    <SidebarInset class="min-w-0">
      <slot name="banners" />
      <ShellTopBar :shell="shell" />
      <div id="content" tabindex="-1" class="min-w-0 flex-1 outline-none">
        <slot />
      </div>
    </SidebarInset>
  </SidebarProvider>
</template>
