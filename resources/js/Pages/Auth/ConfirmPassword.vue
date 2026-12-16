<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head, useForm } from '@inertiajs/vue3'
import FormField from '../../Components/FormField.vue'

// Plain by intention: §8.14 makes branding a closed registry of design tokens,
// and anything invented here would sit outside it. The form posts to Fortify's
// own handler, which owns the password check; §8.13.5's
// step-up lands here and goes back to where the person was.
defineProps({
  installationName: { type: String, required: true },
  t: { type: Object, required: true },
})

const form = useForm({ password: '' })
const submit = () => form.post('/user/confirm-password', { onFinish: () => form.reset() })
</script>

<template>
  <Head :title="t.title" />

  <main class="mx-auto max-w-sm p-8">
    <h1 class="text-xl font-semibold">{{ t.title }}</h1>
    <p class="mt-2 text-sm text-gray-600">{{ t.intro }}</p>

    <form
      class="mt-6 space-y-4"
      method="post"
      action="/user/confirm-password"
      novalidate
      @submit.prevent="submit"
    >
      <FormField
        v-model="form.password"
        :label="t.password"
        name="password"
        type="password"
        autocomplete="current-password"
        required
        :error="form.errors.password"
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
