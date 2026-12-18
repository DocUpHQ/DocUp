<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  A page's heading: its `<h1>`, a sentence saying what the page is for, and
  the page's own actions on the right (RM-323). The actions wrap below the
  title on a narrow screen and nothing is cut off (WCAG 1.4.10).
-->
<script setup>
defineProps({
  title: { type: String, required: true },
  intro: { type: String, default: undefined },
})
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-4">
    <div class="min-w-0">
      <h1 class="text-2xl leading-tight font-bold break-words sm:text-[1.75rem]">{{ title }}</h1>
      <p v-if="intro" class="text-muted-foreground mt-1.5 max-w-[80ch] text-[0.9375rem]">
        {{ intro }}
      </p>
      <slot name="below" />
    </div>
    <div v-if="$slots.default" class="flex flex-wrap gap-3">
      <slot />
    </div>
  </div>
</template>
