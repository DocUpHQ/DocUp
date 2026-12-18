<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  A state said as a sentence (RM-323), with the tone's icon in front of it.
  `StatusBadge` is for a state that is one or two words; a sentence in a pill
  wraps badly, and cutting it short would lose what it says (WCAG 1.4.10).

  Never colour alone (WCAG 1.4.1): only the icon is coloured, and the sentence
  beside it is ordinary text that says the same thing.
-->
<script setup>
import { CircleCheck, CircleDashed, CircleX, Info, TriangleAlert } from '@lucide/vue'

defineProps({
  tone: { type: String, default: 'neutral' },
  icon: { type: [Object, Function], default: undefined },
})

const TONES = {
  success: { classes: 'text-success', icon: CircleCheck },
  warning: { classes: 'text-warning', icon: TriangleAlert },
  danger: { classes: 'text-destructive', icon: CircleX },
  info: { classes: 'text-primary', icon: Info },
  neutral: { classes: 'text-muted-foreground', icon: CircleDashed },
}
</script>

<template>
  <span class="flex items-start gap-2" :data-tone="tone">
    <component
      :is="icon ?? (TONES[tone] ?? TONES.neutral).icon"
      :class="['mt-0.5 size-4 shrink-0', (TONES[tone] ?? TONES.neutral).classes]"
      aria-hidden="true"
    />
    <span class="min-w-0"><slot /></span>
  </span>
</template>
