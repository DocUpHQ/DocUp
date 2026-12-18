<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  A message on the page about what just happened or what the person should
  know (RM-323): the kit's Alert in one of DocUp's tones, with the tone's icon.

  🛑 `role` is the caller's decision and has no safe default beyond "status".
  A refusal is `alert`, which interrupts a screen reader; good news and
  standing information are `status` or `note`, which wait their turn
  (WCAG 4.1.3). The kit's own Alert is always `alert`, which would have made
  "Saved" interrupt.

  Never colour alone (WCAG 1.4.1): the icon repeats the tone and the words say
  what happened.
-->
<script setup>
import { CircleCheck, CircleX, Info, TriangleAlert } from '@lucide/vue'
import { Alert, AlertDescription, AlertTitle } from '@/Components/ui/alert'
import { cn } from '@/lib/utils'

const props = defineProps({
  tone: { type: String, default: 'info' },
  role: { type: String, default: 'status' },
  title: { type: String, default: undefined },
  class: { type: [String, Array, Object], default: undefined },
})

const TONES = {
  success: { classes: 'border-success/40 bg-success-subtle text-success', icon: CircleCheck },
  warning: { classes: 'border-warning/40 bg-warning-subtle text-warning', icon: TriangleAlert },
  danger: {
    classes: 'border-destructive/40 bg-destructive-subtle text-destructive',
    icon: CircleX,
  },
  info: { classes: 'border-primary/30 bg-primary-subtle text-foreground', icon: Info },
}
</script>

<template>
  <Alert
    :role="role"
    :class="cn((TONES[tone] ?? TONES.info).classes, props.class)"
    :data-tone="tone"
  >
    <component :is="(TONES[tone] ?? TONES.info).icon" aria-hidden="true" />
    <AlertTitle v-if="title" class="line-clamp-none">{{ title }}</AlertTitle>
    <AlertDescription class="text-current"><slot /></AlertDescription>
  </Alert>
</template>
