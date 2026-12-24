<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The shell's top bar (RM-323): the sidebar's button, the organisation
  switcher, the search box (RM-325), the appearance menu and the account
  menu.

  - The search box searches the organisation the person is in, and opens a
    page of results there. With no organisation chosen there is nothing to
    search, so no box is drawn: a control with nothing behind it is not
    shipped (§17 P48's amendment).

  The three menus are the kit's dropdown menu, which is where their keyboard
  behaviour comes from: arrow keys move, Escape closes and gives focus back
  to the button, and a letter jumps to an item (WAI-ARIA menu button).

  - 🛑 Nothing here truncates. A long organisation or account name wraps and
    its button grows (`h-auto`, `whitespace-normal`): a name cut off with an
    ellipsis is text the reader cannot get back at 320px or with wider text
    spacing (WCAG 1.4.10, 1.4.12).
  - 🛑 Signing out is a POST, sent by Inertia's `Link`, never a link a
    crawler or a prefetch could follow.
-->
<script setup>
import { Link, router } from '@inertiajs/vue3'
import {
  ChevronDown,
  ChevronsUpDown,
  LogOut,
  Monitor,
  Moon,
  PanelLeft,
  Search,
  Sun,
  UserRound,
} from '@lucide/vue'
import { computed, ref } from 'vue'
import { Avatar, AvatarFallback } from '@/Components/ui/avatar'
import { Button } from '@/Components/ui/button'
import { Input } from '@/Components/ui/input'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/Components/ui/dropdown-menu'
import { useSidebar } from '@/Components/ui/sidebar'
import { initials } from '@/names.js'
import { chooseTheme, storedTheme } from '@/theme.js'

const props = defineProps({ shell: { type: Object, required: true } })

const t = computed(() => props.shell.t ?? {})
const current = computed(() => props.shell.current ?? null)

const { isMobile, open, openMobile, toggleSidebar } = useSidebar()

/* What the button will do, and whether the thing it controls is showing. */
const sidebarShowing = computed(() => (isMobile.value ? openMobile.value : open.value))
const sidebarLabel = computed(() => {
  if (isMobile.value) return t.value.menu

  return open.value ? t.value.collapse : t.value.expand
})

const query = ref('')

function search() {
  if (!current.value) return
  router.get(`/o/${current.value.slug}/search`, { q: query.value.trim() })
}

const theme = ref(storedTheme())
const THEME_ICONS = { system: Monitor, light: Sun, dark: Moon }

function setTheme(value) {
  theme.value = chooseTheme(value)
}
</script>

<template>
  <!-- 🛑 min-h-16 and border-b: the same as ShellSidebar's header, so the two lines meet. -->
  <header
    class="bg-card z-20 flex sm:sticky sm:top-0 min-h-16 flex-wrap items-center gap-2 border-b px-3 py-2 sm:gap-3 sm:px-6"
  >
    <Button
      type="button"
      variant="ghost"
      size="icon"
      class="text-muted-foreground"
      :aria-label="sidebarLabel"
      :aria-expanded="sidebarShowing ? 'true' : 'false'"
      data-shell-collapse
      @click="toggleSidebar"
    >
      <PanelLeft class="size-5" aria-hidden="true" />
    </Button>

    <DropdownMenu>
      <DropdownMenuTrigger as-child>
        <Button
          type="button"
          variant="outline"
          class="order-last h-auto min-h-11 w-full max-w-full min-w-0 shrink justify-start gap-2.5 px-2.5 py-1 text-left whitespace-normal sm:order-none sm:w-auto"
          data-shell-switcher
        >
          <span
            class="bg-primary-subtle text-primary flex size-7 shrink-0 items-center justify-center rounded-sm text-xs font-bold"
            aria-hidden="true"
            >{{ initials(current ? current.name : '?', 1) }}</span
          >
          <span class="sr-only">{{ t.organisation }}: </span>
          <span class="max-w-64 min-w-0 break-words">{{
            current ? current.name : t.no_organisation
          }}</span>
          <span class="sr-only">. {{ t.switch }}</span>
          <ChevronsUpDown class="text-muted-foreground ml-auto sm:ml-0" aria-hidden="true" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent
        align="start"
        class="w-72 max-w-[calc(100vw-1.5rem)]"
        data-shell-switcher-menu
      >
        <DropdownMenuLabel>{{ t.organisation }}</DropdownMenuLabel>
        <DropdownMenuItem
          v-for="organisation in shell.organisations"
          :key="organisation.slug"
          as-child
        >
          <Link
            :href="`/o/${organisation.slug}`"
            :aria-current="current && current.slug === organisation.slug ? 'true' : undefined"
            class="flex items-start justify-between gap-3"
          >
            <span class="min-w-0 font-medium break-words">{{ organisation.name }}</span>
            <code class="text-muted-foreground font-mono text-xs">{{ organisation.slug }}</code>
          </Link>
        </DropdownMenuItem>
        <DropdownMenuSeparator />
        <DropdownMenuItem as-child>
          <Link href="/dashboard" class="text-primary font-semibold">{{
            t.all_organisations
          }}</Link>
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>

    <!--
      A form, so Enter searches and the browser's own search semantics apply.
      The action is the results page, so it works before the page's script
      has run.
    -->
    <form
      v-if="current"
      role="search"
      :aria-label="t.search"
      :action="`/o/${current.slug}/search`"
      method="get"
      class="order-last flex w-full items-center gap-1 sm:order-none sm:w-auto sm:max-w-xs sm:flex-1"
      data-shell-search
      @submit.prevent="search"
    >
      <label for="shell-search" class="sr-only">{{ t.search_label }}</label>
      <Input
        id="shell-search"
        v-model="query"
        name="q"
        type="search"
        :placeholder="t.search_label"
        autocomplete="off"
        spellcheck="false"
        maxlength="100"
        class="min-w-0 flex-1"
      />
      <Button type="submit" variant="ghost" size="icon" :aria-label="t.search">
        <Search class="size-5" aria-hidden="true" />
      </Button>
    </form>

    <div class="ml-auto flex items-center gap-1 sm:gap-2">
      <DropdownMenu>
        <DropdownMenuTrigger as-child>
          <Button
            type="button"
            variant="ghost"
            size="icon"
            class="text-muted-foreground"
            :aria-label="t.theme"
            data-shell-theme
          >
            <component :is="THEME_ICONS[theme]" class="size-5" aria-hidden="true" />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-52" data-shell-theme-menu>
          <DropdownMenuLabel>{{ t.theme }}</DropdownMenuLabel>
          <DropdownMenuRadioGroup :model-value="theme" @update:model-value="setTheme">
            <DropdownMenuRadioItem value="system">{{ t.theme_system }}</DropdownMenuRadioItem>
            <DropdownMenuRadioItem value="light">{{ t.theme_light }}</DropdownMenuRadioItem>
            <DropdownMenuRadioItem value="dark">{{ t.theme_dark }}</DropdownMenuRadioItem>
          </DropdownMenuRadioGroup>
        </DropdownMenuContent>
      </DropdownMenu>

      <DropdownMenu>
        <DropdownMenuTrigger as-child>
          <Button
            type="button"
            variant="ghost"
            class="h-auto min-h-11 max-w-full min-w-0 shrink gap-2.5 px-1.5 py-1 text-left whitespace-normal"
            data-shell-account
          >
            <Avatar>
              <AvatarFallback class="text-xs font-bold" aria-hidden="true">{{
                initials(shell.user.name)
              }}</AvatarFallback>
            </Avatar>
            <span class="sr-only">{{ t.account_menu }}: </span>
            <span class="hidden max-w-48 min-w-0 break-words sm:block">{{ shell.user.name }}</span>
            <span class="sr-only sm:hidden">{{ shell.user.name }}</span>
            <ChevronDown class="text-muted-foreground hidden sm:block" aria-hidden="true" />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent
          align="end"
          class="w-64 max-w-[calc(100vw-1.5rem)]"
          data-shell-account-menu
        >
          <DropdownMenuLabel class="font-normal">
            <span class="block font-semibold break-words">{{ shell.user.name }}</span>
            <span class="text-muted-foreground block break-all">{{ shell.user.email }}</span>
          </DropdownMenuLabel>
          <DropdownMenuSeparator />
          <DropdownMenuItem as-child>
            <Link href="/account">
              <UserRound aria-hidden="true" />
              {{ t.account }}
            </Link>
          </DropdownMenuItem>
          <DropdownMenuSeparator />
          <DropdownMenuItem as-child>
            <Link href="/logout" method="post" as="button" class="w-full" data-shell-sign-out>
              <LogOut aria-hidden="true" />
              {{ t.sign_out }}
            </Link>
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </div>
  </header>
</template>
