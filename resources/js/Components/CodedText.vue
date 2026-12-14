<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
//
// A message whose `code` spans are written in backticks, rendered with those
// spans as <code> (§9.5.2, RM-71). It exists so a sentence like "Pin `latest`
// and `stable` to the top" can live whole in a message file, and a translator
// can move the spans with the word order, without the page reaching for
// v-html. Text is rendered as text, never parsed as markup, so a message file
// cannot inject an element.
import { computed } from 'vue'

const props = defineProps({
  text: { type: String, required: true },
})

const parts = computed(() =>
  props.text.split('`').map((value, index) => ({ value, code: index % 2 === 1 })),
)
</script>

<template>
  <template v-for="(part, index) in parts" :key="index"
    ><code v-if="part.code">{{ part.value }}</code
    ><template v-else>{{ part.value }}</template></template
  >
</template>
