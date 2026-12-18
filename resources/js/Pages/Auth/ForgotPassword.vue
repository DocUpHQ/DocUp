<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head, useForm } from '@inertiajs/vue3'
import FormField from '@/Components/FormField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import { Button } from '@/Components/ui/button'
import CredentialFrame from '@/Layouts/CredentialFrame.vue'

// DocUp's own dashboard theme, from the kit (RM-323). §8.14's tokens are the
// tenant's, a closed registry, and nothing here is one of them. The form posts to Fortify's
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

  <CredentialFrame :title="t.title" :intro="t.intro" :installation-name="installationName">
    <PageNotice v-if="status" tone="success">{{ status }}</PageNotice>

    <form
      class="flex flex-col gap-4"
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

      <Button type="submit" class="w-full" :disabled="form.processing">{{ t.submit }}</Button>
    </form>
  </CredentialFrame>
</template>
