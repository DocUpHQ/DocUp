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

  <CredentialFrame :title="t.title" :installation-name="installationName">
    <!-- A link that is used or out of date is refused against the address. -->
    <PageNotice v-if="form.errors.email" tone="danger" role="alert">
      {{ form.errors.email }}
      <a href="/forgot-password" class="font-semibold underline underline-offset-4">{{
        t.ask_again
      }}</a>
    </PageNotice>

    <form
      class="flex flex-col gap-4"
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
        :help="t.password_help"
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

      <Button type="submit" class="w-full" :disabled="form.processing">{{ t.submit }}</Button>
    </form>
  </CredentialFrame>
</template>
