<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  One labelled text field and what the server said about it. §9.5.1 (WCAG
  3.3.1 and 4.1.3): the message is tied to its field, and announced when it
  arrives.
-->
<script setup>
defineProps({
  label: { type: String, required: true },
  name: { type: String, required: true },
  type: { type: String, default: 'text' },
  error: { type: String, default: undefined },
})

defineOptions({ inheritAttrs: false })

const value = defineModel({ type: String, required: true })
</script>

<template>
  <div>
    <label :for="name" class="block text-sm font-medium">{{ label }}</label>
    <input
      :id="name"
      v-model="value"
      :name="name"
      :type="type"
      v-bind="$attrs"
      :aria-invalid="error ? 'true' : undefined"
      :aria-describedby="error ? `${name}-error` : undefined"
      class="mt-1 block w-full rounded border border-gray-500 px-3 py-2"
    />
    <p v-if="error" :id="`${name}-error`" role="alert" class="mt-1 text-sm text-red-700">
      {{ error }}
    </p>
  </div>
</template>
