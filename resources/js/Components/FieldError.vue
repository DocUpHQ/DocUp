<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  What the server said about one field, announced when it arrives (§9.5.1,
  WCAG 3.3.1 and 4.1.3). The field names this by its id: see `fieldError` in
  messages.js, which gives both sides the same one.
-->
<script setup>
defineProps({
  id: { type: String, required: true },
  message: { type: String, default: undefined },
})
</script>

<template>
  <p v-if="message" :id="id" role="alert" class="mt-1 text-red-700">{{ message }}</p>
</template>
