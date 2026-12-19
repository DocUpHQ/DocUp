<!--
  SPDX-FileCopyrightText: 2023 unovue
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: MIT AND Apache-2.0

  From shadcn-vue, changed for DocUp. The licence is in ../LICENSE.
-->
<script setup>
import { X } from '@lucide/vue'
import { ToastClose } from 'reka-ui'

defineProps({
  // §9.5.2: the button's name comes from a message file.
  label: { type: String, required: true },
})
</script>

<template>
  <ToastClose
    data-slot="toast-close"
    class="text-foreground/60 hover:text-foreground focus:ring-ring absolute top-2 right-2 rounded-md p-1 focus:ring-2 focus:outline-none"
  >
    <X class="size-4" aria-hidden="true" />
    <span class="sr-only">{{ label }}</span>
  </ToastClose>
</template>
