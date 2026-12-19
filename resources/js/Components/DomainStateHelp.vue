<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  RM-343: beside a domain's state, a button that says what the state means
  and what, if anything, to do about it. A dialog rather than a tooltip: the
  "what to do" is a few sentences, and a dialog can be opened by touch and by
  keyboard and read at leisure.
-->
<script setup>
import HelpDialog from '@/Components/HelpDialog.vue'
import { fill } from '@/messages.js'

defineProps({
  state: { type: String, required: true },
  host: { type: String, required: true },
  // The page's `t` (dashboard.domains, which both domain pages share).
  t: { type: Object, required: true },
})
</script>

<template>
  <div v-if="t.state_help?.about?.[state]" class="mt-1">
    <HelpDialog
      variant="link"
      :label="t.state_help.open"
      :aria-label="fill(t.state_help.open_named, { state: t.state_names?.[state] ?? state, host })"
      :title="t.state_names?.[state] ?? state"
      :close-label="t.state_help.close"
    >
      <div class="flex flex-col gap-3 text-sm" :data-state-help="state">
        <p>{{ t.state_help.about[state] }}</p>
        <div>
          <h3 class="font-semibold">{{ t.state_help.todo_heading }}</h3>
          <p>{{ t.state_help.todo[state] }}</p>
        </div>
      </div>
    </HelpDialog>
  </div>
</template>
