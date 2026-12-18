<!--
  SPDX-FileCopyrightText: 2023 unovue
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: MIT AND Apache-2.0

  From shadcn-vue, changed for DocUp. The licence is in ../LICENSE.
-->
<script setup>
const props = defineProps({
  // §9.5.2: the landmark's name comes from a message file, not from here.
  label: { type: String, required: true },
  class: {
    type: [Boolean, null, String, Object, Array],
    required: false,
    skipCheck: true,
  },
})
</script>

<template>
  <nav :aria-label="label" data-slot="breadcrumb" :class="props.class">
    <slot />
  </nav>
</template>
