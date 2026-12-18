<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  An organisation's front page (RM-318, §17 P48): its figures, and the latest
  builds of the projects this person may see. The controller decides both.

  A build's state is written out as well as coloured, so it never rests on
  colour alone (WCAG 1.4.1).
-->
<script setup>
import { Head, Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import { fill } from '../../messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  stats: { type: Object, required: true },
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
    note: fill(props.t.public_projects, { count: props.stats.public_projects }),
    tone: 'bg-blue-50 text-blue-800',
    icon: 'M3 6a1 1 0 0 1 1-1h5l2 2h9a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z',
  },
  {
    key: 'versions',
    label: props.t.versions,
    value: props.stats.versions,
    note: null,
    tone: 'bg-violet-50 text-violet-800',
    icon: 'M6 3v12m0 0a3 3 0 1 0 0 6 3 3 0 0 0 0-6m12-6a3 3 0 1 0 0-6 3 3 0 0 0 0 6m0 0c0 6-12 3-12 9',
  },
  {
    key: 'builds',
    label: fill(props.t.builds, days.value),
    value: props.stats.builds,
    note: `${fill(props.t.published, days.value)}: ${props.stats.published}`,
    tone: 'bg-emerald-50 text-emerald-800',
    icon: 'M4 7h16M4 12h16M4 17h10',
  },
  {
    key: 'failed',
    label: fill(props.t.failed, days.value),
    value: props.stats.failed,
    note: null,
    tone: props.stats.failed > 0 ? 'bg-red-50 text-red-800' : 'bg-slate-100 text-slate-700',
    icon: 'M12 8v5m0 3h.01M10.3 3.9 2.6 17.2A2 2 0 0 0 4.3 20h15.4a2 2 0 0 0 1.7-2.8L13.7 3.9a2 2 0 0 0-3.4 0',
  },
])

const STATE_TONES = {
  queued: 'bg-slate-100 text-slate-800',
  running: 'bg-blue-100 text-blue-900',
  published: 'bg-emerald-100 text-emerald-900',
  success_unpublished: 'bg-amber-100 text-amber-900',
  failed: 'bg-red-100 text-red-900',
  cancelled: 'bg-slate-100 text-slate-800',
}

function when(iso) {
  if (!iso) return ''
  const date = new Date(iso)
  return Number.isNaN(date.getTime()) ? iso : date.toLocaleString()
}
</script>

<template>
  <Head :title="t.title" />

  <main class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
      <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
          <p class="text-xs font-semibold uppercase tracking-wider text-blue-800">
            {{ organisation.name }}
          </p>
          <h1 class="mt-1 text-3xl font-semibold tracking-tight">{{ t.title }}</h1>
          <p class="mt-2 text-slate-600">
            {{ fill(t.intro, { organisation: organisation.name }) }}
          </p>
        </div>
        <Link
          :href="`/o/${organisation.slug}/projects`"
          class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-blue-800"
        >
          {{ t.all_projects }}
        </Link>
      </div>

      <ul class="mt-8 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <li
          v-for="card in cards"
          :key="card.key"
          class="flex items-start gap-4 rounded-xl border border-slate-200 bg-white p-5"
          :data-stat="card.key"
        >
          <span
            :class="['flex h-11 w-11 shrink-0 items-center justify-center rounded-lg', card.tone]"
            aria-hidden="true"
          >
            <svg
              class="h-6 w-6"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="1.75"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <path :d="card.icon" />
            </svg>
          </span>
          <div class="min-w-0">
            <p class="text-sm text-slate-600">{{ card.label }}</p>
            <p class="mt-1 text-2xl font-semibold tabular-nums">{{ card.value }}</p>
            <p v-if="card.note" class="mt-1 text-xs text-slate-600">{{ card.note }}</p>
          </div>
        </li>
      </ul>
    </section>

    <section
      class="mt-6 rounded-2xl border border-slate-200 bg-white shadow-sm"
      aria-labelledby="recent-builds"
    >
      <h2 id="recent-builds" class="border-b border-slate-200 px-6 py-4 text-lg font-semibold">
        {{ t.recent }}
      </h2>

      <p v-if="recent_builds.length === 0" class="px-6 py-8 text-slate-600">{{ t.recent_empty }}</p>

      <div v-else class="overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead class="bg-slate-50 text-xs uppercase tracking-wider text-slate-600">
            <tr>
              <th scope="col" class="px-6 py-3 font-semibold">{{ t.project }}</th>
              <th scope="col" class="px-6 py-3 font-semibold">{{ t.version }}</th>
              <th scope="col" class="px-6 py-3 font-semibold">{{ t.state }}</th>
              <th scope="col" class="px-6 py-3 font-semibold">{{ t.when }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-200">
            <tr v-for="build in recent_builds" :key="build.id">
              <td class="px-6 py-3 font-medium">
                <Link
                  :href="`/o/${organisation.slug}/projects/${build.project_slug}`"
                  class="text-blue-800 underline"
                >
                  {{ build.project }}
                </Link>
              </td>
              <td class="px-6 py-3">
                <code>{{ build.version }}</code>
              </td>
              <td class="px-6 py-3">
                <span
                  :class="[
                    'rounded-full px-2.5 py-1 text-xs font-semibold',
                    STATE_TONES[build.state] ?? STATE_TONES.queued,
                  ]"
                >
                  {{ t.states?.[build.state] ?? build.state }}
                </span>
              </td>
              <td class="px-6 py-3 text-slate-600">
                <time :datetime="build.at ?? undefined">{{ when(build.at) }}</time>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </main>
</template>
