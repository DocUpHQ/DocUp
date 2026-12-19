<!--
  SPDX-FileCopyrightText: 2023 unovue
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: MIT AND Apache-2.0

  From shadcn-vue, changed for DocUp. The licence is in ../LICENSE.
-->
<script setup>
import { reactiveOmit } from '@vueuse/core'
import { cn } from 'cn'
import { ToastViewport } from 'reka-ui'

const props = defineProps({
  // §9.5.2: the region's name comes from a message file.
  label: { type: String, required: false },
  class: {
    type: [Boolean, null, String, Object, Array],
    required: false,
    skipCheck: true,
  },
})

const delegatedProps = reactiveOmit(props, 'class')
</script>

<template>
  <ToastViewport
    data-slot="toast-viewport"
    v-bind="delegatedProps"
    :class="
      cn(
        'fixed top-0 right-0 z-[100] flex max-h-screen w-full flex-col gap-2 p-4 sm:max-w-[420px]',
        props.class,
      )
    "
  />
</template>
