<!--
  SPDX-FileCopyrightText: 2023 unovue
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: MIT AND Apache-2.0

  From shadcn-vue, changed for DocUp. The licence is in ../LICENSE.
-->
<script setup>
import { cn } from 'cn'
import { alertVariants } from '.'

const props = defineProps({
  class: {
    type: [Boolean, null, String, Object, Array],
    required: false,
    skipCheck: true,
  },
  variant: { type: null, required: false },
  // DocUp: the caller says whether this interrupts (`alert`) or waits (`status`, `note`).
  role: { type: String, required: true },
})
</script>

<template>
  <div data-slot="alert" :class="cn(alertVariants({ variant }), props.class)" :role="role">
    <slot />
  </div>
</template>
