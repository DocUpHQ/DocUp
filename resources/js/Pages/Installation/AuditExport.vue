<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The security administrator's audit export (§8.22.1, RM-192): ask for one,
  and take those a worker has finished. `AuditExportController` decides who
  gets here; everyone else gets a 404.

  🛑 The download is a plain link, not an Inertia visit: it answers with a
  file, which Inertia would try to read as a page.
-->
<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import { fill } from '../../messages.js'

defineProps({
  exports: { type: Array, default: () => [] },
  t: { type: Object, required: true },
})

const form = useForm({ from: '', to: '' })
const ask = () => form.post('/installation/audit-export', { onSuccess: () => form.reset() })
</script>

<template>
  <Head :title="t.title" />

  <main class="mx-auto max-w-3xl p-8">
    <p class="text-sm">
      <Link href="/dashboard" class="text-blue-700 underline">{{ t.back }}</Link>
    </p>
    <h1 class="mt-2 text-2xl font-semibold text-slate-900">{{ t.title }}</h1>
    <p class="mt-2 text-sm text-slate-600">{{ t.intro }}</p>

    <form class="mt-6 flex flex-wrap items-end gap-4" @submit.prevent="ask">
      <label class="block text-sm font-medium text-slate-900">
        {{ t.from }}
        <input
          v-model="form.from"
          type="date"
          name="from"
          :aria-invalid="form.errors.from ? 'true' : undefined"
          :aria-describedby="form.errors.from ? 'from-error' : undefined"
          class="mt-1 block rounded border border-slate-500 px-3 py-2"
        />
      </label>
      <label class="block text-sm font-medium text-slate-900">
        {{ t.to }}
        <input
          v-model="form.to"
          type="date"
          name="to"
          :aria-invalid="form.errors.to ? 'true' : undefined"
          :aria-describedby="form.errors.to ? 'to-error' : undefined"
          class="mt-1 block rounded border border-slate-500 px-3 py-2"
        />
      </label>
      <button
        type="submit"
        :disabled="form.processing"
        class="rounded bg-gray-900 px-4 py-2 text-white"
      >
        {{ t.submit }}
      </button>
    </form>
    <p v-if="form.errors.from" id="from-error" role="alert" class="mt-2 text-sm text-red-700">
      {{ form.errors.from }}
    </p>
    <p v-if="form.errors.to" id="to-error" role="alert" class="mt-2 text-sm text-red-700">
      {{ form.errors.to }}
    </p>
    <p class="mt-2 text-sm text-slate-600">{{ t.range_help }}</p>

    <h2 class="mt-10 text-lg font-medium text-slate-900">{{ t.held }}</h2>
    <p v-if="exports.length === 0" class="mt-2 text-sm text-slate-600">{{ t.none }}</p>

    <ul v-else class="mt-4 divide-y divide-slate-200 rounded-lg border border-slate-200">
      <li
        v-for="item in exports"
        :key="item.id"
        class="flex items-center justify-between gap-4 px-4 py-3 text-sm"
      >
        <span class="text-slate-900">
          {{ fill(t[`state_${item.state}`], { at: item.at }) }}
          <span v-if="item.state === 'ready'" class="block text-slate-600">
            {{ fill(t.details, { bytes: item.bytes.toLocaleString(), expires: item.expires }) }}
          </span>
        </span>
        <a
          v-if="item.state === 'ready'"
          :href="`/installation/audit-export/${item.id}`"
          :aria-label="fill(t.download_label, { at: item.at })"
          class="font-medium text-blue-700 underline"
        >
          {{ t.download }}
        </a>
      </li>
    </ul>
  </main>
</template>
