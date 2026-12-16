<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  §9.5.1 (WCAG 1.4.10): on a narrow screen a wide table scrolls by itself and
  the page around it does not. It takes focus, so that a person on a keyboard
  can scroll it too, and so it needs a name.
-->
<script setup>
defineProps({ label: { type: String, required: true } })
</script>

<template>
  <div role="region" tabindex="0" :aria-label="label" class="overflow-x-auto">
    <slot />
  </div>
</template>
