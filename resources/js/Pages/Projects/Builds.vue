<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  Every build of a project, newest first (§8.5.23, §17 P48 D2; RM-319).

  The project's own page shows the last ten and led nowhere. Each row here
  opens the build, where its reason for failing and its log are.

  Reading only: nothing on this page changes anything.
-->
<script setup>
import { Head, Link } from '@inertiajs/vue3'
import { ChevronLeft, ChevronRight } from '@lucide/vue'
import BuildState from '@/Components/BuildState.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import { Button } from '@/Components/ui/button'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

defineProps({
  nav: { type: Object, required: true },
  project: { type: Object, required: true },
  builds: { type: Array, required: true },
  // Requests refused before a build began, with the reason (RM-791).
  refused: { type: Array, default: () => [] },
  pages: { type: Object, required: true },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

/*
 * A build's identifier is 32 characters, and it begins with the time it was
 * made: two builds started together share their first twelve. The last eight
 * are what tells two apart.
 */
function short(id) {
  return id.slice(-8)
}

function when(iso) {
  return new Date(iso).toLocaleString()
}
</script>

<template>
  <Head :title="`${t.title} — ${project.name}`" />

  <ProjectFrame :nav="nav" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro" />

    <PagePanel :title="t.list" flush>
      <p v-if="builds.length === 0" class="text-muted-foreground p-5">{{ t.empty }}</p>
      <Table v-else :label="t.list" class="min-w-[44rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[18%]">{{ t.col_build }}</th>
            <th scope="col" class="w-[18%]">{{ t.col_version }}</th>
            <th scope="col" class="w-[24%]">{{ t.col_state }}</th>
            <th scope="col" class="w-[20%]">{{ t.col_started }}</th>
            <th scope="col" class="w-[20%]">{{ t.col_finished }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="build in builds" :key="build.id" :data-build-row="build.id">
            <th scope="row">
              <Link
                :href="build.href"
                :aria-label="fill(t.open_named, { id: short(build.id) })"
                class="text-primary inline-flex min-h-11 items-center font-mono font-semibold underline-offset-4 hover:underline"
              >
                {{ short(build.id) }}
              </Link>
            </th>
            <td>
              <code class="font-mono break-all">{{ build.version }}</code>
            </td>
            <td>
              <BuildState :state="build.state" :labels="t.states" />
              <span
                v-if="build.queue_position !== null"
                class="text-muted-foreground mt-1 block text-[0.8125rem]"
              >
                {{ fill(t.queue_position, { position: build.queue_position }) }}
              </span>
            </td>
            <td class="text-muted-foreground">
              <time v-if="build.started_at" :datetime="build.started_at">{{
                when(build.started_at)
              }}</time>
              <template v-else>{{ t.not_yet }}</template>
            </td>
            <td class="text-muted-foreground">
              <time v-if="build.finished_at" :datetime="build.finished_at">{{
                when(build.finished_at)
              }}</time>
              <template v-else>{{ t.not_yet }}</template>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>

    <PagePanel v-if="refused.length > 0" :title="t.refused" data-refused-requests>
      <p class="text-muted-foreground mb-4">{{ t.refused_intro }}</p>
      <ul class="flex flex-col gap-4">
        <li v-for="request in refused" :key="request.id" :data-refused-request="request.id">
          <p class="text-muted-foreground text-[0.8125rem]">
            <time v-if="request.at" :datetime="request.at">{{ when(request.at) }}</time>
            · <code class="font-mono break-all">{{ request.version }}</code> ·
            <code class="font-mono break-all">{{ request.identifier }}</code>
          </p>
          <p>{{ request.message }}</p>
        </li>
      </ul>
    </PagePanel>

    <nav
      v-if="pages.previous || pages.next"
      :aria-label="t.pages_label"
      class="flex flex-wrap justify-between gap-3"
      data-build-pages
    >
      <Button v-if="pages.previous" as-child variant="outline">
        <Link :href="pages.previous" rel="prev">
          <ChevronLeft aria-hidden="true" />
          {{ t.previous }}
        </Link>
      </Button>
      <span v-else />
      <Button v-if="pages.next" as-child variant="outline">
        <Link :href="pages.next" rel="next">
          {{ t.next }}
          <ChevronRight aria-hidden="true" />
        </Link>
      </Button>
    </nav>
  </PageBody>
</template>
