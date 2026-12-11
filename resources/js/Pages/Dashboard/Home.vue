<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  Where a signed-in person lands (RM-24, O-03): the organisations whose
  dashboards they can open. `DashboardHomeController` decides the list with the
  same rule `ResolveOrganisation` applies to each `/o/{organisation}` request,
  so every link here opens.
-->
<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'

defineProps({
    organisations: { type: Array, required: true },
    t: { type: Object, required: true },
})

const signOut = useForm({})
</script>

<template>
    <Head :title="t.title" />

    <main class="mx-auto max-w-2xl p-8">
        <div class="flex items-baseline justify-between gap-4">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">{{ t.title }}</h1>
            <form @submit.prevent="signOut.post('/logout')">
                <button type="submit" :disabled="signOut.processing" class="text-sm text-slate-600 underline dark:text-slate-400">
                    {{ t.sign_out }}
                </button>
            </form>
        </div>

        <p v-if="organisations.length === 0" class="mt-6 text-slate-600 dark:text-slate-400">{{ t.empty }}</p>

        <template v-else>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-400">{{ t.intro }}</p>

            <ul class="mt-6 divide-y divide-slate-200 rounded-lg border border-slate-200 dark:divide-slate-800 dark:border-slate-800">
                <li v-for="organisation in organisations" :key="organisation.slug" class="flex items-center justify-between gap-4 px-4 py-3">
                    <span>
                        <span class="font-medium text-slate-900 dark:text-slate-100">{{ organisation.name }}</span>
                        <code class="ml-2 text-xs text-slate-500">{{ organisation.slug }}</code>
                    </span>
                    <Link :href="`/o/${organisation.slug}/projects`" class="text-sm font-medium text-blue-700 underline dark:text-blue-400">
                        {{ t.open }}
                    </Link>
                </li>
            </ul>
        </template>
    </main>
</template>
