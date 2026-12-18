<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  A name's initials on the brand tint (RM-323): something for the eye to find
  a row by. Always beside the name it stands for and hidden from a screen
  reader, which would otherwise read "S H, Staff handbook".
-->
<script setup>
import { initials } from '@/names.js'
import { cn } from '@/lib/utils'

const props = defineProps({
  name: { type: String, required: true },
  size: { type: String, default: 'md' },
  class: { type: [String, Array, Object], default: undefined },
})

const SIZES = {
  sm: 'size-7 rounded-sm text-xs',
  md: 'size-10 rounded-md text-sm',
  lg: 'size-14 rounded-xl text-lg',
}
</script>

<template>
  <span
    aria-hidden="true"
    :class="
      cn(
        'bg-primary-subtle text-primary flex shrink-0 items-center justify-center font-bold',
        SIZES[size],
        props.class,
      )
    "
    >{{ initials(name) }}</span
  >
</template>
