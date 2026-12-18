<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  Where a signed-in person lands (RM-24, O-03): the organisations whose
  dashboards they can open. `DashboardHomeController` decides the list with the
  same rule `ResolveOrganisation` applies to each `/o/{organisation}` request,
  so every link here opens.

  🛑 No `dark:` classes, like every other page in the default layout. That
  layout has no dark surface, so this page's `dark:` text was light text on
  white under a dark system preference, at 1.04:1 for the heading. The real-
  browser contrast sweep found it (RM-74, tests/Browser/dashboard-contrast).
  A dark dashboard is a layout's change, not one page's.
-->
<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'

defineProps({
  organisations: { type: Array, required: true },
  can_export_audit: { type: Boolean, default: false },
  can_create_organisation: { type: Boolean, default: false },
  t: { type: Object, required: true },
})

const signOut = useForm({})
</script>

<template>
  <Head :title="t.title" />

  <main class="mx-auto max-w-2xl p-8">
    <div class="flex items-baseline justify-between gap-4">
      <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
        {{ t.title }}
      </h1>
      <form @submit.prevent="signOut.post('/logout')">
        <button
          type="submit"
          :disabled="signOut.processing"
          class="text-sm text-slate-600 underline"
        >
          {{ t.sign_out }}
        </button>
      </form>
    </div>

    <!--
      RM-316: the installation owner of a new installation used to read "an
      administrator of one can invite you", with nobody to invite them.
      Creating an organisation is a command or the API (operator guide, "Your
      first project"), so the page says which.
    -->
    <div v-if="organisations.length === 0 && can_create_organisation" class="mt-6 text-slate-600">
      <p>{{ t.empty_owner }}</p>
      <pre
        class="mt-3 overflow-x-auto rounded bg-slate-100 p-3 text-sm text-slate-900"
      ><code>{{ t.empty_owner_command }}</code></pre>
      <p class="mt-3">{{ t.empty_owner_next }}</p>
    </div>

    <p v-else-if="organisations.length === 0" class="mt-6 text-slate-600">
      {{ t.empty }}
    </p>

    <template v-else>
      <p class="mt-2 text-sm text-slate-600">{{ t.intro }}</p>

      <ul class="mt-6 divide-y divide-slate-200 rounded-lg border border-slate-200">
        <li
          v-for="organisation in organisations"
          :key="organisation.slug"
          class="flex items-center justify-between gap-4 px-4 py-3"
        >
          <span>
            <span class="font-medium text-slate-900">{{ organisation.name }}</span>
            <code class="ml-2 text-xs text-slate-500">{{ organisation.slug }}</code>
          </span>
          <Link
            :href="`/o/${organisation.slug}/projects`"
            class="text-sm font-medium text-blue-700 underline"
          >
            {{ t.open }}
          </Link>
        </li>
      </ul>
    </template>

    <p v-if="can_export_audit" class="mt-8 text-sm">
      <Link href="/installation/audit-export" class="font-medium text-blue-700 underline">
        {{ t.audit_export }}
      </Link>
    </p>
  </main>
</template>
