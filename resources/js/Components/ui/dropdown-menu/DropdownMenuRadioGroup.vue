<!--
  SPDX-FileCopyrightText: 2023 unovue
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: MIT AND Apache-2.0

  From shadcn-vue, changed for DocUp. The licence is in ../LICENSE.
-->
<script setup>
import { DropdownMenuRadioGroup, useForwardPropsEmits } from 'reka-ui'

const props = defineProps({
  modelValue: { type: null, required: false },
  asChild: { type: Boolean, required: false },
  as: { type: [String, Object, Function], required: false },
})
const emits = defineEmits(['update:modelValue'])

const forwarded = useForwardPropsEmits(props, emits)
</script>

<template>
  <DropdownMenuRadioGroup data-slot="dropdown-menu-radio-group" v-bind="forwarded">
    <slot />
  </DropdownMenuRadioGroup>
</template>
