<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  One titled card (RM-323): the kit's Card, with DocUp's header strip, as a
  region named by its own heading (WCAG 1.3.1, 2.4.6). Every section of every
  dashboard page is one of these, which is what makes two pages look like the
  same product.

  `flush` is for a table or a list that runs to the card's edges. The `intro`
  slot is for a sentence that carries a `<code>` span.
-->
<script setup>
import { useId } from 'vue'
import { Card } from '@/Components/ui/card'
import { cn } from '@/lib/utils'

const props = defineProps({
  title: { type: String, required: true },
  intro: { type: String, default: undefined },
  flush: { type: Boolean, default: false },
  // The heading's level. The page's own outline decides it.
  level: { type: Number, default: 2 },
  class: { type: [String, Array, Object], default: undefined },
})

const headingId = useId()
</script>

<template>
  <Card
    role="region"
    :class="cn('gap-0 overflow-hidden py-0', props.class)"
    :aria-labelledby="headingId"
  >
    <div
      class="flex min-h-14 flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b px-5 py-3"
    >
      <div class="min-w-0">
        <component :is="`h${level}`" :id="headingId" class="text-base font-semibold break-words">
          {{ title }}
        </component>
        <p
          v-if="intro || $slots.intro"
          class="text-muted-foreground mt-0.5 text-sm [&_code]:font-mono"
        >
          <slot name="intro">{{ intro }}</slot>
        </p>
      </div>
      <div v-if="$slots.action" class="flex flex-wrap items-center gap-2">
        <slot name="action" />
      </div>
    </div>
    <div :class="flush ? '' : 'p-5'">
      <slot />
    </div>
  </Card>
</template>
