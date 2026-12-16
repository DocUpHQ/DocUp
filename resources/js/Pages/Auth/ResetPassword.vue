<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head, useForm } from '@inertiajs/vue3'
import FormField from '../../Components/FormField.vue'

// Plain by intention: §8.14 makes branding a closed registry of design tokens,
// and anything invented here would sit outside it. The form posts to Fortify's
// own handler, which owns the token check and the password rules.
const props = defineProps({
  installationName: { type: String, required: true },
  token: { type: String, required: true },
  email: { type: String, default: '' },
  t: { type: Object, required: true },
})

// The link carries both. Without them every reset is refused.
const form = useForm({
  token: props.token,
  email: props.email,
  password: '',
  password_confirmation: '',
})
const submit = () =>
  form.post('/reset-password', {
    onFinish: () => form.reset('password', 'password_confirmation'),
  })
</script>

<template>
  <Head :title="t.title" />

  <main class="mx-auto max-w-sm p-8">
    <h1 class="text-xl font-semibold">{{ t.title }}</h1>

    <!-- A link that is used or out of date is refused against the address. -->
    <p
      v-if="form.errors.email"
      role="alert"
      class="mt-4 rounded bg-red-50 p-3 text-sm text-red-900"
    >
      {{ form.errors.email }}
      <a href="/forgot-password" class="underline">{{ t.ask_again }}</a>
    </p>

    <form
      class="mt-6 space-y-4"
      method="post"
      action="/reset-password"
      novalidate
      @submit.prevent="submit"
    >
      <FormField
        v-model="form.password"
        :label="t.password"
        name="password"
        type="password"
        autocomplete="new-password"
        required
        :error="form.errors.password"
      />
      <FormField
        v-model="form.password_confirmation"
        :label="t.confirm"
        name="password_confirmation"
        type="password"
        autocomplete="new-password"
        required
        :error="form.errors.password_confirmation"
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
