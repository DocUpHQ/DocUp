<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  A build's state as a label (RM-323). One mapping from state to tone, so the
  overview and a project's own page cannot colour the same state differently.

  `labels` are the page's translated names. A state with no name is shown as
  the server sent it: a new state is then visible, not blank.
-->
<script setup>
import { CircleCheck, CircleDashed, CircleX, Clock, LoaderCircle, TriangleAlert } from '@lucide/vue'
import StatusBadge from '@/Components/StatusBadge.vue'

defineProps({
  state: { type: String, required: true },
  labels: { type: Object, default: () => ({}) },
})

const STATES = {
  queued: { tone: 'neutral', icon: Clock },
  running: { tone: 'info', icon: LoaderCircle },
  published: { tone: 'success', icon: CircleCheck },
  // Built, and nobody can read it yet: worth a look, and not a failure.
  success_unpublished: { tone: 'warning', icon: TriangleAlert },
  failed: { tone: 'danger', icon: CircleX },
  cancelled: { tone: 'neutral', icon: CircleDashed },
}
</script>

<template>
  <StatusBadge
    :tone="(STATES[state] ?? STATES.queued).tone"
    :icon="(STATES[state] ?? STATES.queued).icon"
    :data-build-state="state"
  >
    {{ labels?.[state] ?? state }}
  </StatusBadge>
</template>
