<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head } from '@inertiajs/vue3'
//
// Deliberately plain. Branding is a closed token registry (SPEC 8.14), and
// anything invented here would sit outside it.
defineProps({
  organisation: { type: Object, required: true },
  projects: { type: Array, required: true },
  can_manage_repositories: { type: Boolean, default: false },
  t: { type: Object, required: true },
})
</script>

<template>
  <Head :title="organisation.name" />

  <main class="mx-auto max-w-3xl p-8">
    <h1 class="text-2xl font-semibold">{{ organisation.name }}</h1>

    <p v-if="can_manage_repositories" class="mt-2">
      <a :href="`/o/${organisation.slug}/repositories`" class="text-sm underline">{{
        t.repositories
      }}</a>
    </p>

    <ul v-if="projects.length" class="mt-6 divide-y">
      <li v-for="project in projects" :key="project.uuid" class="py-3">
        <a :href="`/o/${organisation.slug}/projects/${project.slug}`" class="font-medium underline">
          {{ project.name }}
        </a>
        <span class="ml-2 text-sm text-gray-500">{{ project.visibility }}</span>
      </li>
    </ul>

    <p v-else class="mt-6 text-gray-500">{{ t.empty }}</p>
  </main>
</template>
