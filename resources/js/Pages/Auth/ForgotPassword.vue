<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head, useForm } from '@inertiajs/vue3'
import FormField from '../../Components/FormField.vue'

// Plain by intention: §8.14 makes branding a closed registry of design tokens,
// and anything invented here would sit outside it. The form posts to Fortify's
// own handler, which owns the token and the §8.13.5 throttling.
defineProps({
  installationName: { type: String, required: true },
  status: { type: String, default: null },
  t: { type: Object, required: true },
})

const form = useForm({ email: '' })
const submit = () => form.post('/forgot-password', { onSuccess: () => form.reset() })
</script>

<template>
  <Head :title="t.title" />

  <main class="mx-auto max-w-sm p-8">
    <h1 class="text-xl font-semibold">{{ t.title }}</h1>
    <p class="mt-2 text-sm text-gray-600">{{ t.intro }}</p>

    <p v-if="status" role="status" class="mt-4 rounded bg-green-50 p-3 text-sm text-green-900">
      {{ status }}
    </p>

    <form
      class="mt-6 space-y-4"
      method="post"
      action="/forgot-password"
      novalidate
      @submit.prevent="submit"
    >
      <FormField
        v-model="form.email"
        :label="t.email"
        name="email"
        type="email"
        autocomplete="email"
        required
        :error="form.errors.email"
      />

      <button
        type="submit"
        :disabled="form.processing"
        class="w-full rounded bg-gray-900 px-3 py-2 text-white disabled:opacity-60"
      >
        {{ t.submit }}
      </button>
    </form>
  </main>
</template>
