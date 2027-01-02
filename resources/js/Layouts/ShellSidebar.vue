<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The shell's sidebar (RM-323): DocUp's mark, and the pages this person can
  open, in groups. On a wide screen it folds to icons; on a narrow one the
  kit shows it as a drawer over the page.

  🛑 Folded, each link keeps its name. The label is hidden from the eye and
  left for a screen reader, and the kit shows it as a tooltip on hover and on
  focus, so an icon is never the only way to know where a link goes
  (WCAG 1.1.1, 2.4.4).
-->
<script setup>
import { Link } from '@inertiajs/vue3'
import {
  Activity,
  BookOpen,
  Bot,
  Building2,
  FileText,
  GitBranch,
  Globe,
  KeyRound,
  LayoutGrid,
  LogIn,
  Palette,
  ScrollText,
  UserRound,
  Users,
  Webhook,
} from '@lucide/vue'
import { computed } from 'vue'
import BrandMark from '@/Components/BrandMark.vue'
import {
  Sidebar,
  SidebarContent,
  SidebarGroup,
  SidebarGroupLabel,
  SidebarHeader,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
  useSidebar,
} from '@/Components/ui/sidebar'

const props = defineProps({
  shell: { type: Object, required: true },
  url: { type: String, required: true },
})

const sidebar = useSidebar()

/*
 * RM-695: on a phone the menu is a drawer over the page, and following a
 * link in it left it open over the page the link opened. Any link closes
 * it; on a wide screen it is not a drawer, and this changes nothing.
 */
function closeOnLink(event) {
  if (
    sidebar.isMobile.value &&
    event.target instanceof Element &&
    event.target.closest('a[href]')
  ) {
    sidebar.setOpenMobile(false)
  }
}

const t = computed(() => props.shell.t ?? {})
const current = computed(() => props.shell.current ?? null)

/*
 * One list, so the sidebar and its tests read the same thing. `exact` decides
 * which entry is the current page: the overview only on its own address, the
 * others on theirs, anything under them, and any address listed in `also`. A group with nothing in it for
 * this person is not drawn, so no heading stands over an empty space.
 */
const sections = computed(() => {
  const out = []
  const can = props.shell.can ?? {}

  if (current.value) {
    const base = `/o/${current.value.slug}`

    out.push({
      key: 'main',
      label: null,
      items: [{ key: 'overview', href: base, icon: LayoutGrid, exact: true }],
    })
    out.push({
      key: 'content',
      label: t.value.content,
      items: [
        {
          key: 'projects',
          href: `${base}/projects`,
          icon: BookOpen,
          // Creating a project is part of Projects. Its address is not under
          // `/projects/`, where it would shadow a project named `new`.
          also: [`${base}/new-project`],
        },
      ],
    })

    const organisation = []
    if (can.repositories) {
      organisation.push({ key: 'repositories', href: `${base}/repositories`, icon: GitBranch })
    }
    if (can.members) {
      organisation.push({ key: 'members', href: `${base}/members`, icon: UserRound })
    }
    if (can.domains) {
      organisation.push({ key: 'domains', href: `${base}/domains`, icon: Globe })
    }
    if (can.teams) {
      organisation.push({ key: 'teams', href: `${base}/teams`, icon: Users })
    }
    if (can.webhooks) {
      organisation.push({ key: 'webhooks', href: `${base}/webhooks`, icon: Webhook })
    }
    if (can.tokens) {
      organisation.push({ key: 'tokens', href: `${base}/tokens`, icon: KeyRound })
    }
    // SPEC 8.24.1: the organisation's agent access, for whoever may change it.
    if (can.agents) {
      organisation.push({ key: 'agents', href: `${base}/agents`, icon: Bot })
    }
    // SPEC 8.14.1 (RM-660): the theme every project in the organisation inherits.
    if (can.organisation_theme) {
      organisation.push({ key: 'organisation_theme', href: `${base}/theme`, icon: Palette })
    }
    // SPEC 8.12.3 (RM-411): the organisation's own sign-in methods.
    if (can.sign_in_methods) {
      organisation.push({ key: 'sign_in_methods', href: `${base}/sign-in-methods`, icon: LogIn })
    }
    if (can.audit) {
      organisation.push({ key: 'audit', href: `${base}/audit`, icon: ScrollText })
    }
    if (organisation.length) {
      out.push({ key: 'organisation', label: t.value.organisation, items: organisation })
    }
  }

  // Whoever may create organisations gets the page that lists every one and
  // creates them; everyone else gets the list of their own.
  const installation = [
    can.installation_organisations
      ? { key: 'organisations', href: '/installation/organisations', icon: Building2 }
      : { key: 'organisations', href: '/dashboard', icon: Building2, exact: true },
  ]
  if (can.health) {
    installation.push({ key: 'health', href: '/installation/health', icon: Activity })
  }
  // SPEC 8.24.13: MCP for the whole installation.
  if (can.mcp) {
    installation.push({ key: 'mcp', href: '/installation/mcp', icon: Bot })
  }
  // SPEC 8.14.12 (RM-660): the installation's theme, which sign-in pages show.
  if (can.installation_theme) {
    installation.push({ key: 'installation_theme', href: '/installation/theme', icon: Palette })
  }
  // SPEC 8.12.3 (RM-411): the installation's own sign-in methods.
  if (can.installation_sign_in_methods) {
    installation.push({
      key: 'installation_sign_in_methods',
      href: '/installation/sign-in-methods',
      icon: LogIn,
    })
  }
  if (can.audit_export) {
    installation.push({
      key: 'audit_export',
      href: '/installation/audit-export',
      icon: FileText,
    })
  }
  out.push({ key: 'installation', label: t.value.installation, items: installation })

  return out
})

function isCurrent(item) {
  const path = props.url.split('?')[0]

  if (item.exact) return path === item.href

  return path === item.href || path.startsWith(`${item.href}/`) || (item.also ?? []).includes(path)
}
</script>

<template>
  <Sidebar
    collapsible="icon"
    :mobile-title="t.navigation"
    :mobile-description="t.navigation_description"
    :close-label="t.close_menu"
    data-shell-sidebar
  >
    <!-- 🛑 h-16 and border-b: the same as ShellTopBar's, so the two lines meet. -->
    <SidebarHeader
      @click="closeOnLink"
      class="h-16 shrink-0 flex-row items-center border-b px-5 group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:px-0"
    >
      <Link
        :href="current ? `/o/${current.slug}` : '/dashboard'"
        class="focus-visible:outline-ring flex rounded-md focus-visible:outline-2 focus-visible:outline-offset-4"
      >
        <!--
          One of the two, by the sidebar's state. The wrapper decides which:
          a class on the mark itself would be merged with the mark's own
          display, and both showed.
        -->
        <span class="group-data-[collapsible=icon]:hidden"><BrandMark variant="logo" /></span>
        <span class="hidden group-data-[collapsible=icon]:block"
          ><BrandMark variant="symbol"
        /></span>
      </Link>
    </SidebarHeader>

    <SidebarContent>
      <nav :aria-label="t.main_navigation" class="flex flex-col py-2" @click="closeOnLink">
        <SidebarGroup
          v-for="section in sections"
          :key="section.key"
          class="px-3 py-1"
          :data-shell-group="section.key"
        >
          <SidebarGroupLabel v-if="section.label">{{ section.label }}</SidebarGroupLabel>
          <SidebarMenu>
            <SidebarMenuItem v-for="item in section.items" :key="item.key">
              <SidebarMenuButton as-child :is-active="isCurrent(item)" :tooltip="t[item.key]">
                <Link
                  :href="item.href"
                  :aria-current="isCurrent(item) ? 'page' : undefined"
                  :data-shell-link="item.key"
                >
                  <component :is="item.icon" aria-hidden="true" />
                  <span>{{ t[item.key] }}</span>
                </Link>
              </SidebarMenuButton>
            </SidebarMenuItem>
          </SidebarMenu>
        </SidebarGroup>
      </nav>
    </SidebarContent>
  </Sidebar>
</template>
