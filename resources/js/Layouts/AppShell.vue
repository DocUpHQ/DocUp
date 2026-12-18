<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The dashboard's application shell (RM-318, §17 P48): a sidebar, a top bar
  with the organisation switcher and the account menu, and the page.

  🛑 Before this, every page was a bare column with its own links, and there
  was no way from any page to one's own account: the owner of the first real
  installation (zeus, RM-84) could not find where to change their password.

  - **Where it shows.** Signed in, on every page but the sign-in family
    (`Auth/*`). Those pages run before there is anyone to show a menu to, and
    the two-factor challenge must not offer a way round itself.
  - **What it offers.** Only links whose routes the person can open: the
    server decides `shell.can` with the same capabilities the routes check,
    so the menu never shows a door that answers 403.
  - **Landmarks.** The page keeps its own `<main>`. The shell adds a banner, a
    navigation and a skip link, so there is still one `main` (WCAG 1.3.1).
  - 🛑 Nothing in the frame truncates. At 320px (WCAG 1.4.10) and with wider
    text spacing (1.4.12) a long organisation name wraps instead: a name cut
    off with an ellipsis is text the reader cannot get back. The browser
    layout test caught the switcher widening the page to 351px.
  - 🛑 Movement only for people who have not asked for less (WCAG 2.3.3).
    `motion-safe:` on every transition: with reduced motion the sidebar
    snaps. The browser layout test runs with reduced motion, resizes from
    1280px to 320px and measures at once, and caught the column still sliding
    its 256px padding away: a page 490px wide.
  - 🛑 The page column is ordinary block layout, not a flex column. A flex
    item cannot shrink below its widest unbreakable content, so a page with a
    long URL or a wide table widened the whole page to 490px at 320px. In
    block layout each page overflows, or scrolls its own table, exactly as it
    did before the shell.
  - 🛑 The page background is `slate-50`, not anything darker. The older pages
    set secondary text in `gray-500` and `slate-500`, which reach 4.5:1 on
    `slate-50` (4.6 and 4.56) and fall short on `slate-100` (4.41 and 4.34).
    The real-browser contrast sweep caught it (RM-74).
  - 🛑 No `dark:` classes, for the reason the pages give: the default layout
    has no dark surface, and a dark shell around light pages would be both.
-->
<script setup>
import { Link, usePage } from '@inertiajs/vue3'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'

const page = usePage()
const shell = computed(() => page.props.shell ?? null)
const t = computed(() => shell.value?.t ?? {})
const framed = computed(
  () => shell.value !== null && !String(page.component ?? '').startsWith('Auth/'),
)

const current = computed(() => shell.value?.current ?? null)
const url = computed(() => String(page.url ?? ''))

/** The sidebar collapses to icons on a wide screen, and slides over on a narrow one. */
const STORAGE_KEY = 'docup.sidebar.collapsed'
const collapsed = ref(false)
const drawerOpen = ref(false)
const switcherOpen = ref(false)
const accountOpen = ref(false)

const initials = computed(() => {
  const name = String(shell.value?.user?.name ?? '').trim()
  const parts = name.split(/\s+/).filter(Boolean)
  return (
    ((parts[0]?.[0] ?? '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase() ||
    '?'
  )
})

/*
 * One list, so the sidebar and its tests read the same thing. `match` decides
 * which entry is the current page: the overview only on its own address, the
 * others on theirs and anything under them.
 */
const sections = computed(() => {
  const out = []
  const can = shell.value?.can ?? {}

  if (current.value) {
    const base = `/o/${current.value.slug}`
    const items = [
      { key: 'overview', href: base, icon: 'home', exact: true },
      { key: 'projects', href: `${base}/projects`, icon: 'folder' },
    ]
    if (can.repositories) {
      items.push({ key: 'repositories', href: `${base}/repositories`, icon: 'code' })
    }
    out.push({ key: 'organisation', label: current.value.name, items })
  }

  const installation = [{ key: 'organisations', href: '/dashboard', icon: 'building', exact: true }]
  if (can.audit_export) {
    installation.push({ key: 'audit_export', href: '/installation/audit-export', icon: 'shield' })
  }
  out.push({ key: 'installation', label: t.value.installation, items: installation })

  return out
})

function isCurrent(item) {
  const path = url.value.split('?')[0]
  return item.exact ? path === item.href : path === item.href || path.startsWith(`${item.href}/`)
}

/** Paths for a small icon set drawn here, so the shell needs no icon library. */
const ICONS = {
  home: 'M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z',
  folder: 'M3 6a1 1 0 0 1 1-1h5l2 2h9a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z',
  code: 'm8 8-4 4 4 4M16 8l4 4-4 4M13.5 5l-3 14',
  building:
    'M4 21V4a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v17M15 9h4a1 1 0 0 1 1 1v11M8 7h3M8 11h3M8 15h3M3 21h18',
  shield: 'M12 3 4 6v6c0 4.5 3.4 8.3 8 9 4.6-.7 8-4.5 8-9V6z',
  user: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8m-7 9a7 7 0 0 1 14 0',
}

function toggleCollapsed() {
  collapsed.value = !collapsed.value
  try {
    window.localStorage.setItem(STORAGE_KEY, collapsed.value ? '1' : '0')
  } catch {
    // Private browsing refuses storage; the choice lasts for this page instead.
  }
}

function closeMenus() {
  switcherOpen.value = false
  accountOpen.value = false
}

function onKeydown(event) {
  if (event.key === 'Escape') {
    closeMenus()
    drawerOpen.value = false
  }
}

function onClick(event) {
  if (!(event.target instanceof Element) || !event.target.closest('[data-shell-menu]')) {
    closeMenus()
  }
}

onMounted(() => {
  try {
    collapsed.value = window.localStorage.getItem(STORAGE_KEY) === '1'
  } catch {
    collapsed.value = false
  }
  document.addEventListener('keydown', onKeydown)
  document.addEventListener('click', onClick)
})

onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKeydown)
  document.removeEventListener('click', onClick)
})
</script>

<template>
  <slot v-if="!framed" />

  <div v-else class="min-h-screen bg-slate-50 text-slate-900" data-shell>
    <a
      href="#content"
      class="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-4 focus:z-50 focus:rounded focus:bg-white focus:px-4 focus:py-2 focus:shadow"
    >
      {{ t.skip }}
    </a>

    <!-- The narrow screen's drawer sits over the page, behind this scrim. -->
    <div
      v-if="drawerOpen"
      class="fixed inset-0 z-30 bg-slate-900/40 lg:hidden"
      aria-hidden="true"
      @click="drawerOpen = false"
    />

    <aside
      :class="[
        'fixed inset-y-0 left-0 z-40 flex flex-col border-r border-slate-200 bg-white motion-safe:transition-all motion-safe:duration-200',
        collapsed ? 'lg:w-20' : 'lg:w-64',
        drawerOpen ? 'w-64 translate-x-0' : 'w-64 -translate-x-full lg:translate-x-0',
      ]"
      data-shell-sidebar
    >
      <div class="flex h-16 items-center gap-3 border-b border-slate-200 px-5">
        <span
          class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-blue-700 text-white"
          aria-hidden="true"
        >
          <svg
            class="h-5 w-5"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
            stroke-linejoin="round"
          >
            <path d="M6 3h8l4 4v14H6zM14 3v4h4M9 12h6M9 16h6" />
          </svg>
        </span>
        <span :class="['text-lg font-semibold tracking-tight', collapsed ? 'lg:sr-only' : '']">
          {{ page.props.installationName ?? 'DocUp' }}
        </span>
        <button
          type="button"
          class="ml-auto rounded p-1 text-slate-600 hover:bg-slate-100 lg:hidden"
          :aria-label="t.close_menu"
          @click="drawerOpen = false"
        >
          <svg
            class="h-5 w-5"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
          >
            <path d="M6 6l12 12M18 6 6 18" stroke-linecap="round" />
          </svg>
        </button>
      </div>

      <nav :aria-label="t.main_navigation" class="flex-1 overflow-y-auto px-3 py-4">
        <div v-for="section in sections" :key="section.key" class="mb-6">
          <p
            :class="[
              'mb-2 break-words px-3 text-xs font-semibold uppercase tracking-wider text-slate-600',
              collapsed ? 'lg:sr-only' : '',
            ]"
          >
            {{ section.label }}
          </p>
          <ul class="space-y-1">
            <li v-for="item in section.items" :key="item.key">
              <Link
                :href="item.href"
                :aria-current="isCurrent(item) ? 'page' : undefined"
                :title="collapsed ? t[item.key] : undefined"
                :class="[
                  'flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium',
                  isCurrent(item)
                    ? 'bg-blue-50 text-blue-800'
                    : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900',
                ]"
                :data-shell-link="item.key"
              >
                <svg
                  class="h-5 w-5 shrink-0"
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.75"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  aria-hidden="true"
                >
                  <path :d="ICONS[item.icon]" />
                </svg>
                <span :class="collapsed ? 'lg:sr-only' : ''">{{ t[item.key] }}</span>
              </Link>
            </li>
          </ul>
        </div>
      </nav>

      <div class="hidden border-t border-slate-200 p-3 lg:block">
        <button
          type="button"
          class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-sm text-slate-600 hover:bg-slate-100"
          :aria-expanded="collapsed ? 'false' : 'true'"
          data-shell-collapse
          @click="toggleCollapsed"
        >
          <svg
            :class="[
              'h-5 w-5 shrink-0 motion-safe:transition-transform',
              collapsed ? 'rotate-180' : '',
            ]"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="1.75"
            aria-hidden="true"
          >
            <path d="m15 6-6 6 6 6" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
          <span :class="collapsed ? 'lg:sr-only' : ''">{{
            collapsed ? t.expand : t.collapse
          }}</span>
        </button>
      </div>
    </aside>

    <div
      :class="[
        'min-h-screen min-w-0 motion-safe:transition-all motion-safe:duration-200',
        collapsed ? 'lg:pl-20' : 'lg:pl-64',
      ]"
    >
      <header
        class="sticky top-0 z-20 flex min-h-16 items-center gap-3 py-2 border-b border-slate-200 bg-white/95 px-4 backdrop-blur sm:px-6"
      >
        <button
          type="button"
          class="rounded-lg p-2 text-slate-700 hover:bg-slate-100 lg:hidden"
          :aria-label="t.menu"
          :aria-expanded="drawerOpen ? 'true' : 'false'"
          data-shell-drawer
          @click="drawerOpen = true"
        >
          <svg
            class="h-5 w-5"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            aria-hidden="true"
          >
            <path d="M4 7h16M4 12h16M4 17h16" stroke-linecap="round" />
          </svg>
        </button>

        <!-- The organisation switcher. -->
        <div class="relative min-w-0 flex-1 sm:flex-none" data-shell-menu>
          <button
            type="button"
            class="flex w-full min-w-0 items-center gap-3 rounded-lg border border-slate-200 px-3 py-1.5 text-left hover:bg-slate-50"
            :aria-expanded="switcherOpen ? 'true' : 'false'"
            aria-controls="shell-switcher"
            data-shell-switcher
            @click="((switcherOpen = !switcherOpen), (accountOpen = false))"
          >
            <span class="block min-w-0">
              <span
                class="block text-[11px] font-semibold uppercase tracking-wider text-slate-600"
                >{{ t.organisation }}</span
              >
              <span class="block break-words text-sm font-semibold sm:max-w-64">{{
                current ? current.name : t.no_organisation
              }}</span>
            </span>
            <svg
              class="h-4 w-4 shrink-0 text-slate-600"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              aria-hidden="true"
            >
              <path d="m6 9 6 6 6-6" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            <span class="sr-only">{{ t.switch }}</span>
          </button>
          <div
            v-if="switcherOpen"
            id="shell-switcher"
            class="absolute left-0 mt-2 w-72 max-w-[calc(100vw-2rem)] overflow-hidden rounded-xl border border-slate-200 bg-white py-2 shadow-lg"
          >
            <ul>
              <li v-for="organisation in shell.organisations" :key="organisation.slug">
                <Link
                  :href="`/o/${organisation.slug}`"
                  :aria-current="current && current.slug === organisation.slug ? 'true' : undefined"
                  class="flex items-center justify-between px-4 py-2 text-sm hover:bg-slate-50"
                  @click="closeMenus"
                >
                  <span class="min-w-0 break-words font-medium">{{ organisation.name }}</span>
                  <code class="ml-3 text-xs text-slate-600">{{ organisation.slug }}</code>
                </Link>
              </li>
            </ul>
            <div class="mt-2 border-t border-slate-200 pt-2">
              <Link
                href="/dashboard"
                class="block px-4 py-2 text-sm font-medium text-blue-800 hover:bg-slate-50"
                @click="closeMenus"
              >
                {{ t.all_organisations }}
              </Link>
            </div>
          </div>
        </div>

        <div class="hidden sm:ml-auto sm:block" />

        <!-- The account menu. -->
        <div class="relative shrink-0" data-shell-menu>
          <button
            type="button"
            class="flex items-center gap-3 rounded-full p-1 hover:bg-slate-100 sm:pr-3"
            :aria-expanded="accountOpen ? 'true' : 'false'"
            aria-controls="shell-account"
            data-shell-account
            @click="((accountOpen = !accountOpen), (switcherOpen = false))"
          >
            <span
              class="flex h-9 w-9 items-center justify-center rounded-full bg-slate-800 text-sm font-semibold text-white"
              aria-hidden="true"
              >{{ initials }}</span
            >
            <span class="hidden text-sm font-medium sm:block">{{ shell.user.name }}</span>
            <span class="sr-only">{{ t.account_menu }}</span>
          </button>
          <div
            v-if="accountOpen"
            id="shell-account"
            class="absolute right-0 mt-2 w-64 max-w-[calc(100vw-2rem)] overflow-hidden rounded-xl border border-slate-200 bg-white shadow-lg"
          >
            <div class="border-b border-slate-200 px-4 py-3">
              <p class="break-words text-sm font-semibold">{{ shell.user.name }}</p>
              <p class="break-all text-sm text-slate-600">{{ shell.user.email }}</p>
            </div>
            <ul class="py-2">
              <li>
                <Link
                  href="/account"
                  class="flex items-center gap-3 px-4 py-2 text-sm hover:bg-slate-50"
                  @click="closeMenus"
                >
                  <svg
                    class="h-5 w-5 text-slate-600"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.75"
                    stroke-linecap="round"
                    aria-hidden="true"
                  >
                    <path :d="ICONS.user" />
                  </svg>
                  {{ t.account }}
                </Link>
              </li>
              <li>
                <Link
                  href="/logout"
                  method="post"
                  as="button"
                  class="flex w-full items-center gap-3 px-4 py-2 text-left text-sm hover:bg-slate-50"
                  data-shell-sign-out
                >
                  <svg
                    class="h-5 w-5 text-slate-600"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.75"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true"
                  >
                    <path d="M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4M10 16l-4-4 4-4M6 12h10" />
                  </svg>
                  {{ t.sign_out }}
                </Link>
              </li>
            </ul>
          </div>
        </div>
      </header>

      <div id="content" tabindex="-1" class="min-w-0 outline-none">
        <slot />
      </div>
    </div>
  </div>
</template>
