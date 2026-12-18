<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head, useForm } from '@inertiajs/vue3'
import FormField from '@/Components/FormField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import { Button } from '@/Components/ui/button'

// Inside the dashboard's frame (RM-323): the person is signed in, and is
// asked for their password again before something sensitive. The form posts to Fortify's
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

  <PageBody width="narrow">
    <PageHeader :title="t.title" :intro="t.intro" />

    <PagePanel :title="t.password">
      <form
        class="flex max-w-md flex-col gap-4"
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

        <div>
          <Button type="submit" :disabled="form.processing">{{ t.submit }}</Button>
        </div>
      </form>
    </PagePanel>
  </PageBody>
</template>
