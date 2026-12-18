<!--
  SPDX-FileCopyrightText: 2023 unovue
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: MIT AND Apache-2.0

  From shadcn-vue, changed for DocUp. The licence is in ../LICENSE.
-->
<script setup>
import { DropdownMenuTrigger, useForwardProps } from 'reka-ui'

const props = defineProps({
  disabled: { type: Boolean, required: false },
  asChild: { type: Boolean, required: false },
  as: { type: [String, Object, Function], required: false },
})

const forwardedProps = useForwardProps(props)
</script>

<template>
  <DropdownMenuTrigger data-slot="dropdown-menu-trigger" v-bind="forwardedProps">
    <slot />
  </DropdownMenuTrigger>
</template>
