<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The page's one `<main>` (WCAG 1.3.1), at the width and spacing every
  dashboard page shares (RM-323). One component, so two pages cannot disagree
  about their margins, which is how the first dashboard came to look like
  several.
-->
<script setup>
import { cn } from '@/lib/utils'

const props = defineProps({
  // `narrow` for a page that is one form or one short list.
  width: { type: String, default: 'wide' },
  class: { type: [String, Array, Object], default: undefined },
})

const WIDTHS = { wide: 'max-w-[82.5rem]', narrow: 'max-w-3xl' }
</script>

<template>
  <main
    :class="
      cn(
        'mx-auto flex w-full min-w-0 flex-col gap-6 px-4 py-6 sm:px-6 lg:px-8 lg:py-8',
        WIDTHS[width],
        props.class,
      )
    "
  >
    <slot />
  </main>
</template>
