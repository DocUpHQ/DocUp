<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  §9.5.1 (WCAG 2.2.1): a person is told before §8.13.3's idle limit signs them
  out, and one key press keeps them in. Nothing they have typed is lost: the
  page reloads its data and keeps its state.

  The server's clock restarts with every request, and so does this one. A
  request made in another tab is not seen here, so the warning can come early.
  It is never late.
-->
<script setup>
import { router, usePage } from '@inertiajs/vue3'
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { fill } from '../messages.js'

/** How long before the end the warning comes. WCAG asks for 20 seconds. */
const NOTICE_SECONDS = 120

const page = usePage()
const limit = computed(() => page.props.session?.idle_seconds ?? null)
const t = computed(() => page.props.session?.t ?? {})

const dialog = ref(null)
const state = ref('quiet')
let restartedAt = Date.now()
let timer
let stopListening

function restart() {
  restartedAt = Date.now()

  if (state.value === 'warned') {
    dialog.value?.close()
  }

  state.value = 'quiet'
}

async function tick() {
  if (limit.value === null) {
    return
  }

  // From the clock, not by counting: a sleeping laptop runs no timers.
  const left = limit.value - (Date.now() - restartedAt) / 1000
  const next = left <= 0 ? 'ended' : left <= NOTICE_SECONDS ? 'warned' : 'quiet'

  if (next === state.value) {
    return
  }

  state.value = next
  await nextTick()

  if (next !== 'quiet' && !dialog.value.open) {
    dialog.value.showModal()
  }
}

const stay = () => router.reload({ only: ['session'] })

onMounted(() => {
  stopListening = router.on('success', restart)
  timer = setInterval(tick, 1000)
})

onBeforeUnmount(() => {
  stopListening?.()
  clearInterval(timer)
})
</script>

<template>
  <dialog
    v-if="limit !== null"
    ref="dialog"
    role="alertdialog"
    aria-labelledby="session-title"
    aria-describedby="session-text"
    class="m-auto max-w-sm rounded-lg bg-white p-6 text-slate-900 shadow-xl backdrop:bg-slate-900/60"
  >
    <h2 id="session-title" class="text-lg font-semibold">
      {{ state === 'ended' ? t.ended_title : t.title }}
    </h2>
    <p id="session-text" class="mt-2 text-sm text-slate-700">
      {{ state === 'ended' ? fill(t.ended, { minutes: limit / 60 }) : t.text }}
    </p>
    <button
      type="button"
      class="mt-4 rounded bg-gray-900 px-4 py-2 text-sm font-medium text-white"
      @click="state === 'ended' ? dialog.close() : stay()"
    >
      {{ state === 'ended' ? t.close : t.stay }}
    </button>
  </dialog>
</template>
