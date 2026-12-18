<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head, useForm } from '@inertiajs/vue3'
import FormField from '@/Components/FormField.vue'
import { Button } from '@/Components/ui/button'
import CredentialFrame from '@/Layouts/CredentialFrame.vue'

// DocUp's own dashboard theme, from the kit (RM-323). §8.14's tokens are the
// tenant's, a closed registry, and nothing here is one of them. The form posts to Fortify's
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

  <CredentialFrame :title="t.title" :intro="t.intro" :installation-name="installationName">
    <form
      class="flex flex-col gap-4"
      method="post"
      action="/two-factor-challenge"
      novalidate
      @submit.prevent="submit"
    >
      <FormField
        v-model="form.code"
        :label="t.code"
        name="code"
        class="[&_input]:font-mono"
        inputmode="numeric"
        autocomplete="one-time-code"
        :error="form.errors.code"
      />

      <details class="text-sm" :open="Boolean(form.errors.recovery_code)">
        <summary
          class="text-primary inline-flex min-h-11 cursor-pointer items-center font-semibold"
        >
          {{ t.recovery_prompt }}
        </summary>
        <div class="mt-1">
          <FormField
            v-model="form.recovery_code"
            :label="t.recovery_code"
            name="recovery_code"
            autocomplete="off"
            :error="form.errors.recovery_code"
          />
        </div>
      </details>

      <Button type="submit" class="w-full" :disabled="form.processing">{{ t.submit }}</Button>
    </form>
  </CredentialFrame>
</template>
