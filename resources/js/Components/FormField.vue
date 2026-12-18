<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  One labelled text field and what the server said about it, from the kit's
  Field, Label and Input (RM-323). §9.5.1 (WCAG 3.3.1 and 4.1.3): the message
  is tied to its field, and announced when it arrives.

  `help` is a sentence under the field, tied to it the same way, for a rule
  the person needs before they type and not after they are refused
  (WCAG 3.3.2).
-->
<script setup>
import { computed } from 'vue'
import { Field, FieldDescription, FieldLabel } from '@/Components/ui/field'
import { Input } from '@/Components/ui/input'

const props = defineProps({
  label: { type: String, required: true },
  name: { type: String, required: true },
  type: { type: String, default: 'text' },
  error: { type: String, default: undefined },
  help: { type: String, default: undefined },
  // On the field as a whole. Everything else a caller passes is the input's.
  class: { type: [String, Array, Object], default: undefined },
})

defineOptions({ inheritAttrs: false })

const value = defineModel({ type: String, required: true })

const describedBy = computed(
  () =>
    [props.help ? `${props.name}-help` : null, props.error ? `${props.name}-error` : null]
      .filter(Boolean)
      .join(' ') || undefined,
)
</script>

<template>
  <Field :class="['gap-1.5', props.class]" :data-invalid="error ? 'true' : undefined">
    <FieldLabel :for="name">{{ label }}</FieldLabel>
    <Input
      :id="name"
      v-model="value"
      :name="name"
      :type="type"
      v-bind="$attrs"
      :aria-invalid="error ? 'true' : undefined"
      :aria-describedby="describedBy"
    />
    <FieldDescription v-if="help" :id="`${name}-help`">{{ help }}</FieldDescription>
    <p v-if="error" :id="`${name}-error`" role="alert" class="text-destructive text-sm">
      {{ error }}
    </p>
  </Field>
</template>
