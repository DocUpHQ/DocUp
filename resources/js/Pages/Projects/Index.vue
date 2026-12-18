<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  An organisation's projects (RM-318, rebuilt on the kit by RM-323; §17 P48).

  🛑 Why the whole row opens the project. The first list drew each project as
  a card that lit up under the pointer, and only the name inside it was a
  link: the maintainer clicked a card and nothing happened. Here the name and
  "Open" are real links, for a keyboard and a screen reader, and a click
  anywhere else on the row follows the same link.

  🛑 A project this person may not view is listed, as it always was, and is
  not a link: its page answers 404 to them, and a door that does not open is
  worse than no door. The controller decides `can_open` with the same
  capability the project page checks.
-->
<script setup>
import { Head, Link, router } from '@inertiajs/vue3'
import { ChevronRight, GitBranch, Globe, Lock, Plus, UserRound, Users } from '@lucide/vue'
import NameMonogram from '@/Components/NameMonogram.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { Button } from '@/Components/ui/button'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  projects: { type: Array, required: true },
  can_manage_repositories: { type: Boolean, default: false },
  // §17 P48, D2: whether this person may create a project here.
  can_create: { type: Boolean, default: false },
  t: { type: Object, required: true },
})

/* An icon for each visibility level, beside its name and never instead of it. */
const LEVEL_ICONS = { public: Globe, authenticated: UserRound, members: Users, restricted: Lock }

function href(project) {
  return `/o/${props.organisation.slug}/projects/${project.slug}`
}

/*
 * A click on the row, unless it was on something that acts for itself or the
 * person was selecting text to copy a slug.
 */
function openRow(event, project) {
  if (!project.can_open) return
  if (event.target instanceof Element && event.target.closest('a, button')) return
  if (String(window.getSelection?.() ?? '') !== '') return

  router.visit(href(project))
}
</script>

<template>
  <Head :title="t.title" />
  <PageBody>
    <PageHeader :title="t.title" :intro="fill(t.intro, { organisation: organisation.name })">
      <Button v-if="can_manage_repositories" as-child variant="outline">
        <Link :href="`/o/${organisation.slug}/repositories`">
          <GitBranch aria-hidden="true" />
          {{ t.repositories }}
        </Link>
      </Button>
      <Button v-if="can_create" as-child data-new-project>
        <Link :href="`/o/${organisation.slug}/new-project`">
          <Plus aria-hidden="true" />
          {{ t.new }}
        </Link>
      </Button>
    </PageHeader>

    <PagePanel :title="t.list" flush>
      <template #action>
        <span class="text-muted-foreground text-sm" data-project-count>{{
          fill(t.count, { count: projects.length })
        }}</span>
      </template>

      <p v-if="projects.length === 0" class="text-muted-foreground p-5">{{ t.empty }}</p>
      <Table v-else :label="t.list" class="min-w-[40rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[46%]">{{ t.col_project }}</th>
            <th scope="col" class="w-[22%]">{{ t.col_visibility }}</th>
            <th scope="col" class="w-[20%]">{{ t.col_default_version }}</th>
            <th scope="col" class="w-[12%]">
              <span class="sr-only">{{ t.col_open }}</span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="project in projects"
            :key="project.uuid"
            :class="project.can_open ? 'cursor-pointer' : ''"
            :data-project-row="project.slug"
            @click="openRow($event, project)"
          >
            <th scope="row">
              <span class="flex items-center gap-3">
                <NameMonogram :name="project.name" />
                <span class="flex min-w-0 flex-col">
                  <Link
                    v-if="project.can_open"
                    :href="href(project)"
                    class="text-foreground font-semibold break-words underline-offset-4 hover:underline"
                  >
                    {{ project.name }}
                  </Link>
                  <span v-else class="font-semibold break-words">{{ project.name }}</span>
                  <code class="text-muted-foreground font-mono text-[0.8125rem] font-normal">{{
                    project.slug
                  }}</code>
                </span>
              </span>
            </th>
            <td>
              <StatusBadge tone="neutral" :icon="LEVEL_ICONS[project.visibility] ?? Lock">
                {{ t.level_names?.[project.visibility] ?? project.visibility }}
              </StatusBadge>
            </td>
            <td>
              <code v-if="project.default_version" class="font-mono">{{
                project.default_version
              }}</code>
              <span v-else-if="project.can_open" class="text-muted-foreground">{{
                t.no_default_version
              }}</span>
            </td>
            <td class="text-right">
              <Link
                v-if="project.can_open"
                :href="href(project)"
                :aria-label="fill(t.open_named, { name: project.name })"
                class="text-primary inline-flex min-h-11 items-center gap-1 font-semibold underline-offset-4 hover:underline"
              >
                {{ t.open }}
                <ChevronRight class="size-4" aria-hidden="true" />
              </Link>
              <span v-else class="text-muted-foreground text-xs">{{ t.hidden }}</span>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>
  </PageBody>
</template>
