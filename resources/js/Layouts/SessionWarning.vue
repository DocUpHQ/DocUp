<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  §9.5.1 (WCAG 2.2.1): a person is told before either of §8.13.3's limits signs
  them out. Nothing they have typed is lost by answering: the page reloads its
  data and keeps its state.

  - **Idle.** One key press keeps them in. The server's clock restarts with
    every request, and so does this one. Tabs share the time of the last
    request through local storage (RM-697), so working in one tab keeps the
    others quiet. Where storage is refused, a tab counts alone and its warning
    can come early. It is never late.
  - **Absolute (RM-281).** Nothing here moves it: it is what ends a stolen
    session that is kept busy. So it is announced while there is still time to
    save, once, and the button only closes the message.
  - **Ended (RM-344, RM-697).** When either limit passes, the page asks the
    server for the session. A session that has gone answers with the sign-in
    page, which says why; a message left over a page whose session has gone
    only led to a click that failed. A session another tab kept alive answers
    with itself, and the page stays, with whatever was typed in it. When the
    server cannot be reached the page says so and asks again.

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

/** RM-697: where tabs share the time of the last request. */
const SHARED_KEY = 'docup.session.last-request'

/** How long to wait before asking an unreachable server again. */
const RETRY_SECONDS = 10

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
let asking = false
let askedAt = 0
const unreachable = ref(false)

function sharedRequest() {
  try {
    const at = Number(window.localStorage.getItem(SHARED_KEY))

    return Number.isFinite(at) ? at : 0
  } catch {
    return 0
  }
}

function shareRequest(at) {
  try {
    window.localStorage.setItem(SHARED_KEY, String(at))
  } catch {
    // Storage refused: this tab counts alone, and may warn early.
  }
}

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
  shareRequest(restartedAt)
  unreachable.value = false

  // The notice of the absolute limit is still true after a request.
  if (state.value === 'ending') {
    return
  }

  if (dialog.value?.open) {
    dialog.value.close()
  }

  state.value = 'quiet'
}

// RM-697: the server decides whether the session is over. An ended session
// answers with the sign-in page (SignedOut); a live one with itself.
function ask() {
  asking = true
  askedAt = Date.now()

  const failed = () => {
    unreachable.value = true
    nextTick(() => dialog.value && !dialog.value.open && dialog.value.showModal())
  }

  router.reload({
    only: ['session'],
    onNetworkError: failed,
    onHttpException: failed,
    onFinish: () => {
      asking = false
    },
  })
}

function due() {
  // Over is over, until a request succeeds again.
  if (state.value === 'ended' || state.value === 'expired') {
    return state.value
  }

  // Another tab's request restarts this tab's clock too (RM-697).
  restartedAt = Math.max(restartedAt, sharedRequest())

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
  const over = next === 'ended' || next === 'expired'

  // Asked and not answered: again, after a pause, while it stays over.
  if (over && next === state.value) {
    if (!asking && Date.now() - askedAt >= RETRY_SECONDS * 1000) {
      ask()
    }

    return
  }

  if (next === state.value) {
    return
  }

  // RM-344, RM-697: not straight to /login, which lost what was typed when
  // another tab had kept the session alive. The server is asked instead.
  if (over) {
    state.value = next
    ask()

    return
  }

  state.value = next
  await nextTick()

  if (next === 'quiet' && dialog.value?.open) {
    dialog.value.close()
  }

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

const title = computed(() => {
  if (unreachable.value) {
    return t.value.unreachable_title
  }

  return state.value === 'ending' ? t.value.ending_title : t.value.title
})

const text = computed(() => {
  if (unreachable.value) {
    return t.value.unreachable
  }

  return state.value === 'ending'
    ? fill(t.value.ending ?? '', { minutes: minutes.value })
    : t.value.text
})

// A request in another tab, seen as it happens rather than at the next tick.
function storageChanged(event) {
  if (event.key === SHARED_KEY) {
    void tick()
  }
}

onMounted(() => {
  stopListening = router.on('success', restart)
  timer = setInterval(tick, 1000)
  window.addEventListener('storage', storageChanged)
})

onBeforeUnmount(() => {
  stopListening?.()
  clearInterval(timer)
  window.removeEventListener('storage', storageChanged)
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
      <Button v-if="unreachable" type="button" @click="ask()">{{ t.retry }}</Button>
      <Button v-else type="button" @click="state === 'warned' ? stay() : dialog.close()">
        {{ state === 'warned' ? t.stay : t.close }}
      </Button>
    </div>
  </dialog>
</template>
