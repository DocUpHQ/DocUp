<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The top of every project page (RM-323, replacing the row of text links
  RM-281 added): where the page is, which project it belongs to, and a tab bar
  to the project's other pages. §9.5.1 (WCAG 2.4.5, 2.4.8, 3.2.3).

  `App\Projects\ProjectNavigation` decides the tabs, so only pages this person
  may open are offered, the same on every page and in the same order.

  - 🛑 **Tabs to look at, links underneath.** Each tab opens another page, so
    it is a link in a `nav` and the current one carries `aria-current`. The
    ARIA tab pattern is for panels on one page: it would tell a screen reader
    that arrow keys move between tabs and that nothing loads, and neither
    would be true.
  - 🛑 **The tabs wrap; they do not scroll sideways.** At 320px seven tabs do
    not fit on a line. A row that scrolled would be reading in two directions
    (WCAG 1.4.10); wrapped, every tab is on screen.
  - 🛑 **Before `<main>`**, so the main landmark is the way past it
    (WCAG 2.4.1). The project's name here is not a heading: each page's `<h1>`
    is in its own `<main>`.
-->
<script setup>
import { Link } from '@inertiajs/vue3'
import {
  ChartNoAxesColumn,
  FlaskConical,
  Globe,
  Hammer,
  Layers,
  LayoutGrid,
  Link as LinkIcon,
  Lock,
  Palette,
  PanelTop,
  Search,
  UserRound,
  Users,
} from '@lucide/vue'
import { computed } from 'vue'
import NameMonogram from '@/Components/NameMonogram.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import {
  Breadcrumb,
  BreadcrumbItem,
  BreadcrumbLink,
  BreadcrumbList,
  BreadcrumbPage,
  BreadcrumbSeparator,
} from '@/Components/ui/breadcrumb'
import { Card } from '@/Components/ui/card'

const props = defineProps({ nav: { type: Object, required: true } })

const TAB_ICONS = {
  project: LayoutGrid,
  versions: Layers,
  builds: Hammer,
  domains: LinkIcon,
  access: Users,
  search: Search,
  'policy-simulator': FlaskConical,
  analytics: ChartNoAxesColumn,
  theme: Palette,
  'reader-chrome': PanelTop,
}

/* An icon for each visibility level, beside its name and never instead of it. */
const LEVEL_ICONS = { public: Globe, authenticated: UserRound, members: Users, restricted: Lock }

const project = computed(() => props.nav.project ?? null)
const here = computed(() => props.nav.items.find((item) => item.current) ?? null)
// The project's own page is the first tab, whatever it is called.
const home = computed(() => props.nav.items[0] ?? null)
</script>

<template>
  <div
    class="mx-auto flex w-full max-w-[82.5rem] min-w-0 flex-col gap-3 px-4 pt-6 sm:px-6 lg:px-8 lg:pt-8"
    data-project-frame
  >
    <Breadcrumb v-if="nav.trail" :label="nav.trail.label">
      <BreadcrumbList>
        <BreadcrumbItem>
          <BreadcrumbLink as-child>
            <Link :href="nav.trail.projects_href">{{ nav.trail.projects }}</Link>
          </BreadcrumbLink>
        </BreadcrumbItem>
        <BreadcrumbSeparator />
        <BreadcrumbItem v-if="here && home && here.key !== home.key">
          <BreadcrumbLink as-child>
            <Link :href="home.href">{{ project ? project.name : home.label }}</Link>
          </BreadcrumbLink>
        </BreadcrumbItem>
        <BreadcrumbSeparator v-if="here && home && here.key !== home.key" />
        <BreadcrumbItem>
          <BreadcrumbPage>{{
            here && home && here.key !== home.key
              ? here.label
              : project
                ? project.name
                : home?.label
          }}</BreadcrumbPage>
        </BreadcrumbItem>
      </BreadcrumbList>
    </Breadcrumb>

    <Card class="gap-0 overflow-hidden py-0">
      <div v-if="project" class="flex flex-wrap items-center gap-x-5 gap-y-3 p-5">
        <NameMonogram :name="project.name" size="lg" />
        <div class="min-w-0 flex-1 basis-64">
          <p class="text-xl leading-tight font-bold break-words" data-project-name>
            {{ project.name }}
          </p>
          <div
            class="text-muted-foreground mt-2 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm"
          >
            <StatusBadge
              v-if="project.visibility"
              tone="neutral"
              :icon="LEVEL_ICONS[project.visibility.level] ?? Lock"
              data-project-visibility
            >
              {{ project.visibility.label }}
            </StatusBadge>
            <span v-if="project.default_version">
              {{ project.default_version.label }}
              <code class="text-foreground font-mono font-semibold">{{
                project.default_version.slug
              }}</code>
            </span>
          </div>
        </div>
      </div>

      <nav
        :aria-label="nav.label"
        :class="['flex flex-wrap gap-x-1 px-3', project ? 'border-t' : '']"
        data-project-tabs
      >
        <Link
          v-for="item in nav.items"
          :key="item.key"
          :href="item.href"
          :aria-current="item.current ? 'page' : undefined"
          :data-testid="`nav-${item.key}`"
          :class="[
            'focus-visible:outline-ring inline-flex min-h-12 items-center gap-2 border-b-2 px-3 text-sm focus-visible:outline-2 focus-visible:-outline-offset-2',
            item.current
              ? 'border-primary text-foreground font-semibold [&>svg]:text-primary'
              : 'text-muted-foreground hover:bg-muted hover:text-foreground border-transparent font-medium',
          ]"
        >
          <component :is="TAB_ICONS[item.key] ?? LayoutGrid" class="size-4" aria-hidden="true" />
          {{ item.label }}
        </Link>
      </nav>
    </Card>
  </div>
</template>
