<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  One tick box with its label, and a sentence of help under it (RM-323), from
  the kit's Checkbox. The label is a real `<label>`, so a click on the words
  ticks the box and a screen reader reads them as its name (WCAG 1.3.1, 2.5.8).

  The words are the default slot, so a label can carry a `<code>` span.

  🛑 Give it no `name`. With one, the kit draws a second, hidden input for a
  browser's own form post, 1 pixel square at the corner of the page, where the
  browser test found it lying on the skip link (WCAG 2.5.8). Every dashboard
  form is sent from its state by Inertia, so the name bought nothing.
-->
<script setup>
import { computed, useId } from 'vue'
import { Checkbox } from '@/Components/ui/checkbox'

defineOptions({ inheritAttrs: false })

const props = defineProps({
  // Given when something else must know the id, such as a test.
  id: { type: String, default: undefined },
  help: { type: String, default: undefined },
  class: { type: [String, Array, Object], default: undefined },
})

const model = defineModel({ type: Boolean, required: true })

const generated = useId()
const fieldId = computed(() => props.id ?? generated)
</script>

<template>
  <!--
    `relative`, because a checkbox with a name brings a hidden input placed
    absolutely. Without it that input sat in the page's top corner, on the
    "Skip to content" link.
  -->
  <div :class="['relative flex items-start gap-3', props.class]">
    <Checkbox
      :id="fieldId"
      v-model="model"
      v-bind="$attrs"
      :aria-describedby="help ? `${fieldId}-help` : undefined"
    />
    <div class="min-w-0 pt-px text-sm">
      <label :for="fieldId" class="font-medium [&_code]:font-mono"><slot /></label>
      <p v-if="help" :id="`${fieldId}-help`" class="text-muted-foreground">{{ help }}</p>
    </div>
  </div>
</template>
