<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  A state as a label (RM-323): the kit's Badge in one of DocUp's five tones.

  🛑 Never colour alone (WCAG 1.4.1). The slot is the word, and it is
  required; the icon repeats the tone for somebody who cannot tell the
  colours apart, and it is decoration to a screen reader, which has the word.
  Each tone's text is at least 4.5:1 on its tint (`kit.css`).
-->
<script setup>
import { Ban, CircleCheck, CircleX, LoaderCircle, TriangleAlert } from '@lucide/vue'
import { Badge } from '@/Components/ui/badge'
import { cn } from '@/lib/utils'

const props = defineProps({
  tone: { type: String, default: 'neutral' },
  // Another icon for the same tone, or `false` for none.
  icon: { type: [Object, Function, Boolean], default: undefined },
  class: { type: [String, Array, Object], default: undefined },
})

const TONES = {
  success: { classes: 'bg-success-subtle text-success', icon: CircleCheck },
  warning: { classes: 'bg-warning-subtle text-warning', icon: TriangleAlert },
  danger: { classes: 'bg-destructive-subtle text-destructive', icon: CircleX },
  info: { classes: 'bg-primary-subtle text-primary', icon: LoaderCircle },
  neutral: { classes: 'bg-muted text-muted-foreground', icon: Ban },
}
</script>

<template>
  <Badge
    variant="outline"
    :class="
      cn(
        'gap-1.5 border-transparent px-2.5 py-1 text-xs font-semibold [&>svg]:size-3.5',
        (TONES[tone] ?? TONES.neutral).classes,
        props.class,
      )
    "
    :data-tone="tone"
  >
    <component
      :is="icon === undefined ? (TONES[tone] ?? TONES.neutral).icon : icon"
      v-if="icon !== false"
      aria-hidden="true"
    />
    <slot />
  </Badge>
</template>
