<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  An organisation's front page (RM-318, rebuilt on the kit by RM-323; §17
  P48): its figures, and the latest builds of the projects this person may
  see. The controller decides both.

  A build's state is a word with an icon as well as a colour, so it never
  rests on colour alone (WCAG 1.4.1).
-->
<script setup>
import { Head, Link } from '@inertiajs/vue3'
import { BookOpen, CircleX, Layers, Package } from '@lucide/vue'
import { computed } from 'vue'
import BuildState from '@/Components/BuildState.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import { Button } from '@/Components/ui/button'
import { Card } from '@/Components/ui/card'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  stats: { type: Object, required: true },
  // In the person's language and number, chosen on the server (RM-784, B38-10).
  public_projects_note: { type: String, default: '' },
  window_days: { type: Number, required: true },
  recent_builds: { type: Array, required: true },
  t: { type: Object, required: true },
})

const days = computed(() => ({ days: props.window_days }))

const cards = computed(() => [
  {
    key: 'projects',
    label: props.t.projects,
    value: props.stats.projects,
    note: props.public_projects_note,
    icon: BookOpen,
  },
  {
    key: 'versions',
    label: props.t.versions,
    value: props.stats.versions,
    note: props.t.no_note,
    icon: Layers,
  },
  {
    key: 'builds',
    label: fill(props.t.builds, days.value),
    value: props.stats.builds,
    note: `${fill(props.t.published, days.value)}: ${props.stats.published}`,
    icon: Package,
  },
  {
    key: 'failed',
    label: fill(props.t.failed, days.value),
    value: props.stats.failed,
    note: props.t.no_note,
    icon: CircleX,
    // Red only when there is something to look at: a red zero is an alarm
    // with nothing behind it.
    alarm: props.stats.failed > 0,
  },
])

function when(iso) {
  if (!iso) return ''
  const date = new Date(iso)
  return Number.isNaN(date.getTime()) ? iso : date.toLocaleString()
}
</script>

<template>
  <Head :title="t.title" />
  <PageBody>
    <PageHeader :title="t.title">
      <Button as-child>
        <Link :href="`/o/${organisation.slug}/projects`">{{ t.all_projects }}</Link>
      </Button>
    </PageHeader>

    <ul class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <li v-for="card in cards" :key="card.key" :data-stat="card.key">
        <Card class="h-full gap-1.5 p-5">
          <div class="flex items-center justify-between gap-2">
            <p class="text-muted-foreground text-sm font-semibold">{{ card.label }}</p>
            <span
              :class="[
                'flex size-9 shrink-0 items-center justify-center rounded-md',
                card.alarm
                  ? 'bg-destructive-subtle text-destructive'
                  : 'bg-primary-subtle text-primary',
              ]"
              aria-hidden="true"
            >
              <component :is="card.icon" class="size-[1.125rem]" />
            </span>
          </div>
          <p class="text-3xl leading-tight font-bold tabular-nums">{{ card.value }}</p>
          <p class="text-muted-foreground text-sm">{{ card.note }}</p>
        </Card>
      </li>
    </ul>

    <PagePanel :title="t.recent" flush>
      <p v-if="recent_builds.length === 0" class="text-muted-foreground p-5">
        {{ t.recent_empty }}
      </p>
      <Table v-else :label="t.recent" class="min-w-[36rem]">
        <thead>
          <tr>
            <th scope="col">{{ t.project }}</th>
            <th scope="col">{{ t.version }}</th>
            <th scope="col">{{ t.state }}</th>
            <th scope="col">{{ t.when }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="build in recent_builds" :key="build.id">
            <th scope="row">
              <Link
                :href="`/o/${organisation.slug}/projects/${build.project_slug}`"
                class="text-primary font-semibold underline-offset-4 hover:underline"
              >
                {{ build.project }}
              </Link>
            </th>
            <td>
              <code class="font-mono">{{ build.version }}</code>
            </td>
            <td>
              <BuildState :state="build.state" :labels="t.states" />
            </td>
            <td class="text-muted-foreground">
              <time :datetime="build.at ?? undefined">{{ when(build.at) }}</time>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>
  </PageBody>
</template>
