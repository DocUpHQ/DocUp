<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head, Link } from '@inertiajs/vue3'
//
// An organisation's projects, inside the application shell (RM-318). Branding
// is a closed token registry (SPEC 8.14), so the page uses the shell's own
// neutral palette and nothing invented beside it.
defineProps({
  organisation: { type: Object, required: true },
  projects: { type: Array, required: true },
  can_manage_repositories: { type: Boolean, default: false },
  t: { type: Object, required: true },
})

const TONES = {
  public: 'bg-emerald-100 text-emerald-900',
  members: 'bg-blue-100 text-blue-900',
  restricted: 'bg-amber-100 text-amber-900',
}
</script>

<template>
  <Head :title="organisation.name" />

  <main class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <p class="text-xs font-semibold uppercase tracking-wider text-blue-800">
          {{ organisation.name }}
        </p>
        <h1 class="mt-1 text-3xl font-semibold tracking-tight">{{ t.title }}</h1>
      </div>
      <Link
        v-if="can_manage_repositories"
        :href="`/o/${organisation.slug}/repositories`"
        class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold hover:bg-slate-50"
      >
        {{ t.repositories }}
      </Link>
    </div>

    <ul v-if="projects.length" class="mt-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
      <li
        v-for="project in projects"
        :key="project.uuid"
        class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm hover:border-blue-300"
      >
        <div class="flex items-start justify-between gap-3">
          <Link
            :href="`/o/${organisation.slug}/projects/${project.slug}`"
            class="text-lg font-semibold text-slate-900 underline decoration-slate-300 underline-offset-4 hover:decoration-blue-700"
          >
            {{ project.name }}
          </Link>
          <span
            :class="[
              'shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold',
              TONES[project.visibility] ?? 'bg-slate-100 text-slate-800',
            ]"
          >
            {{ project.visibility }}
          </span>
        </div>
        <p class="mt-2 text-sm text-slate-600">
          <code>{{ project.slug }}</code>
        </p>
      </li>
    </ul>

    <p v-else class="mt-6 rounded-2xl border border-slate-200 bg-white p-8 text-slate-600">
      {{ t.empty }}
    </p>
  </main>
</template>
