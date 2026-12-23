<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  A value shown once, with a button that copies it (RM-786, B40-16, B39-7).

  🛑 It says "Copied" only when the browser said it copied. The three pages
  that had this each said so before the copy finished and never took it
  back, so a new secret appeared with "Copied" already beside it, and a
  dashboard reached over plain HTTP, which has no clipboard, claimed a copy
  that never happened. A secret shown once and not copied means rotating
  again. Where the browser cannot or will not copy, the value is selected and
  the person is told to copy it by hand.

  The message is a live region, so a screen reader hears the outcome.
-->
<script setup>
import { Copy } from '@lucide/vue'
import { ref, watch } from 'vue'
import { Button } from '@/Components/ui/button'

defineOptions({ inheritAttrs: false })

const props = defineProps({
  value: { type: String, required: true },
  copy: { type: String, required: true },
  copied: { type: String, required: true },
  byHand: { type: String, required: true },
})

const outcome = ref(null)
const shown = ref(null)

// A new value has not been copied, whatever happened to the last one.
watch(
  () => props.value,
  () => (outcome.value = null),
)

async function copyValue() {
  outcome.value = null

  try {
    if (!navigator.clipboard?.writeText) throw new Error('no clipboard')
    await navigator.clipboard.writeText(props.value)
    outcome.value = 'copied'
  } catch {
    window.getSelection()?.selectAllChildren(shown.value)
    outcome.value = 'by_hand'
  }
}
</script>

<template>
  <span class="flex flex-wrap items-center gap-3">
    <code ref="shown" class="text-foreground font-mono break-all">{{ value }}</code>
    <Button type="button" variant="outline" size="sm" v-bind="$attrs" @click="copyValue">
      <Copy aria-hidden="true" />
      {{ copy }}
    </Button>
    <span role="status" data-copy-outcome>{{
      outcome === 'copied' ? copied : outcome === 'by_hand' ? byHand : ''
    }}</span>
  </span>
</template>
