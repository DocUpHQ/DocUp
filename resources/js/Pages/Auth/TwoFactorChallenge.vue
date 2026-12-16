<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head, useForm } from '@inertiajs/vue3'
import FormField from '../../Components/FormField.vue'

// Plain by intention: §8.14 makes branding a closed registry of design tokens,
// and anything invented here would sit outside it. The form posts to Fortify's
// own handler, which owns the check and the §8.13.5 throttling.
defineProps({
  installationName: { type: String, required: true },
  t: { type: Object, required: true },
})

// One or the other. Neither is `required`, because the browser would then
// refuse to send a recovery code without the code the person cannot produce.
const form = useForm({ code: '', recovery_code: '' })
const submit = () => form.post('/two-factor-challenge', { onFinish: () => form.reset() })
</script>

<template>
  <Head :title="t.title" />

  <main class="mx-auto max-w-sm p-8">
    <h1 class="text-xl font-semibold">{{ t.title }}</h1>
    <p class="mt-2 text-sm text-gray-600">{{ t.intro }}</p>

    <form
      class="mt-6 space-y-4"
      method="post"
      action="/two-factor-challenge"
      novalidate
      @submit.prevent="submit"
    >
      <FormField
        v-model="form.code"
        :label="t.code"
        name="code"
        inputmode="numeric"
        autocomplete="one-time-code"
        :error="form.errors.code"
      />

      <details class="text-sm" :open="Boolean(form.errors.recovery_code)">
        <summary class="cursor-pointer text-gray-600">{{ t.recovery_prompt }}</summary>
        <div class="mt-2">
          <FormField
            v-model="form.recovery_code"
            :label="t.recovery_code"
            name="recovery_code"
            autocomplete="off"
            :error="form.errors.recovery_code"
          />
        </div>
      </details>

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
