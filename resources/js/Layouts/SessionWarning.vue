<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  §9.5.1 (WCAG 2.2.1): a person is told before either of §8.13.3's limits signs
  them out. Nothing they have typed is lost by answering: the page reloads its
  data and keeps its state.

  - **Idle.** One key press keeps them in. The server's clock restarts with
    every request, and so does this one. A request made in another tab is not
    seen here, so the warning can come early. It is never late.
  - **Absolute (RM-281).** Nothing here moves it: it is what ends a stolen
    session that is kept busy. So it is announced while there is still time to
    save, once, and the button only closes the message.
  - **Ended (RM-344).** When either limit passes, the page goes to the
    sign-in page, which says why. A message left over a page whose session
    has gone only led to a click that failed.

  🛑 The browser's own `<dialog>`, not the kit's alert dialog (RM-323). It is
  opened by a clock and not by a button, over any page and any open menu,
  and the browser's modal is the one thing certain to be on top of them all
  and to hold the keyboard. It wears the kit's colours and its button, so it
  looks like every other dialog in the dashboard.
-->
<script setup>
import { router, usePage } from '@inertiajs/vue3'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Button } from '@/Components/ui/button'
import { fill } from '@/messages.js'

/** How long before the idle limit the warning comes. WCAG asks for 20 seconds. */
const NOTICE_SECONDS = 120

/** And before the absolute one, which needs time to finish something. */
const ENDING_NOTICE_SECONDS = 600

const page = usePage()
const limit = computed(() => page.props.session?.idle_seconds ?? null)
const t = computed(() => page.props.session?.t ?? {})

const dialog = ref(null)
const state = ref('quiet')
const minutes = ref(0)
let restartedAt = Date.now()
let endsAt = Infinity
let told = false
let timer
let stopListening

// Only when the server has sent a new figure. A partial reload keeps the old
// one, and counting it again from now would put the end too late.
watch(
  () => page.props.session?.ends_in_seconds ?? null,
  (left) => {
    const end = left === null ? Infinity : Date.now() + left * 1000

    // More than a minute later is another session, which gets its own notice.
    if (end > endsAt + 60_000) {
      told = false
    }

    endsAt = end
  },
  { immediate: true },
)

function restart() {
  restartedAt = Date.now()

  // The notice of the absolute limit is still true after a request.
  if (state.value === 'ending') {
    return
  }

  if (state.value === 'warned') {
    dialog.value?.close()
  }

  state.value = 'quiet'
}

function due() {
  // Over is over, until a request succeeds again.
  if (state.value === 'ended' || state.value === 'expired') {
    return state.value
  }

  // From the clock, not by counting: a sleeping laptop runs no timers.
  const idle = limit.value - (Date.now() - restartedAt) / 1000
  const end = (endsAt - Date.now()) / 1000

  if (Math.min(idle, end) <= 0) {
    return end <= 0 ? 'expired' : 'ended'
  }

  if (idle <= NOTICE_SECONDS && idle < end) {
    return 'warned'
  }

  if (end <= ENDING_NOTICE_SECONDS && !told) {
    minutes.value = Math.ceil(end / 60)

    return 'ending'
  }

  return 'quiet'
}

async function tick() {
  if (limit.value === null) {
    return
  }

  const next = due()

  if (next === state.value) {
    return
  }

  // RM-344: the server has ended the session by now. Asking it for the
  // sign-in page makes it say so: it answers with a full page load of the
  // sign-in page, which tells the person why. Had another tab kept the
  // session alive, the same request simply lands them in the dashboard.
  if (next === 'ended' || next === 'expired') {
    state.value = next
    router.visit('/login')

    return
  }

  state.value = next
  await nextTick()

  if (next !== 'quiet' && !dialog.value.open) {
    dialog.value.showModal()
  }
}

const stay = () => router.reload({ only: ['session'] })

// Escape closes the dialog too, so this is where the notice counts as read.
function closed() {
  if (state.value === 'ending') {
    told = true
    state.value = 'quiet'
  }
}

const title = computed(() => (state.value === 'ending' ? t.value.ending_title : t.value.title))

const text = computed(() =>
  state.value === 'ending' ? fill(t.value.ending ?? '', { minutes: minutes.value }) : t.value.text,
)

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
    @close="closed"
    class="bg-popover text-popover-foreground m-auto w-[calc(100%-2rem)] max-w-md rounded-lg border p-6 shadow-lg backdrop:bg-black/60"
  >
    <h2 id="session-title" class="text-lg font-semibold">
      {{ title }}
    </h2>
    <p id="session-text" class="text-muted-foreground mt-2 text-sm">
      {{ text }}
    </p>
    <div class="mt-5 flex justify-end">
      <Button type="button" @click="state === 'warned' ? stay() : dialog.close()">
        {{ state === 'warned' ? t.stay : t.close }}
      </Button>
    </div>
  </dialog>
</template>
