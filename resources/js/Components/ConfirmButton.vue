<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  §9.5.1 (WCAG 3.3.4, RM-281): a button for something that cannot be undone.
  It asks first, and acts only on the second press.

  The dialog is the browser's own, so it holds focus while it is open, Escape
  closes it, and focus goes back to the button. Cancel comes first in it, so
  that is what focus lands on and what a second Enter presses.
-->
<script setup>
import { ref, useId } from 'vue'

defineOptions({ inheritAttrs: false })

defineProps({
  label: { type: String, required: true },
  question: { type: String, required: true },
  cancel: { type: String, required: true },
})

const emit = defineEmits(['confirm'])
const dialog = ref(null)
const questionId = useId()

function confirm() {
  dialog.value.close()
  emit('confirm')
}
</script>

<template>
  <span>
    <button type="button" aria-haspopup="dialog" v-bind="$attrs" @click="dialog.showModal()">
      {{ label }}
    </button>
    <dialog
      ref="dialog"
      role="alertdialog"
      :aria-labelledby="questionId"
      class="m-auto max-w-sm rounded-lg bg-white p-6 text-left text-sm whitespace-normal text-slate-900 shadow-xl backdrop:bg-slate-900/60"
    >
      <p :id="questionId">{{ question }}</p>
      <div class="mt-4 flex gap-3">
        <button
          type="button"
          class="rounded border border-gray-500 px-4 py-2"
          @click="dialog.close()"
        >
          {{ cancel }}
        </button>
        <button
          type="button"
          class="rounded bg-red-700 px-4 py-2 font-medium text-white"
          data-testid="confirm"
          @click="confirm"
        >
          {{ label }}
        </button>
      </div>
    </dialog>
  </span>
</template>
