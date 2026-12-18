<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  A label, the control it names, a sentence of help under it and what the
  server said about it (RM-323), from the kit's Field parts. For any control:
  a select, a text area, an input with a name another field on the page also
  uses. `FormField` is the short form for one plain text input.

  🛑 The slot is handed `field`: the `id` the label points at,
  `aria-describedby` naming the help and the error, and `aria-invalid` when
  there is an error. The page binds it to the control (`v-bind="field"`) and
  cannot mistype any of the three (WCAG 1.3.1, 3.3.1, 3.3.2). The error is
  announced when it arrives (WCAG 4.1.3).
-->
<script setup>
import { computed, useId } from 'vue'
import { Field, FieldDescription, FieldLabel } from '@/Components/ui/field'

const props = defineProps({
  label: { type: String, required: true },
  // Given when something else must know the id, a test or a second label.
  id: { type: String, default: undefined },
  help: { type: String, default: undefined },
  error: { type: String, default: undefined },
  // The error's id, where a test or another page already knows it by one.
  errorId: { type: String, default: undefined },
  class: { type: [String, Array, Object], default: undefined },
})

const generated = useId()
const fieldId = computed(() => props.id ?? generated)
const helpId = computed(() => (props.help ? `${fieldId.value}-help` : undefined))
const errorElementId = computed(() => props.errorId ?? `${fieldId.value}-error`)
const describedBy = computed(
  () =>
    [helpId.value, props.error ? errorElementId.value : null].filter(Boolean).join(' ') ||
    undefined,
)
const field = computed(() => ({
  id: fieldId.value,
  'aria-describedby': describedBy.value,
  'aria-invalid': props.error ? 'true' : undefined,
}))
</script>

<template>
  <Field :class="['gap-1.5', props.class]" :data-invalid="error ? 'true' : undefined">
    <FieldLabel :for="fieldId">{{ label }}</FieldLabel>
    <slot :id="fieldId" :described-by="describedBy" :field="field" />
    <FieldDescription v-if="help" :id="helpId">{{ help }}</FieldDescription>
    <p v-if="error" :id="errorElementId" role="alert" class="text-destructive text-sm">
      {{ error }}
    </p>
  </Field>
</template>
