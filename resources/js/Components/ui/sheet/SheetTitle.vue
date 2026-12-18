<!--
  SPDX-FileCopyrightText: 2023 unovue
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: MIT AND Apache-2.0

  From shadcn-vue, changed for DocUp. The licence is in ../LICENSE.
-->
<script setup>
import { reactiveOmit } from '@vueuse/core'
import { cn } from 'cn'
import { DialogTitle } from 'reka-ui'

const props = defineProps({
  asChild: { type: Boolean, required: false },
  as: { type: [String, Object, Function], required: false },
  class: {
    type: [Boolean, null, String, Object, Array],
    required: false,
    skipCheck: true,
  },
})

const delegatedProps = reactiveOmit(props, 'class')
</script>

<template>
  <DialogTitle
    data-slot="sheet-title"
    :class="cn('text-foreground font-semibold', props.class)"
    v-bind="delegatedProps"
  >
    <slot />
  </DialogTitle>
</template>
