<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The security administrator's audit export (§8.22.1, RM-192): ask for one,
  and take those a worker has finished. `AuditExportController` decides who
  gets here; everyone else gets a 404.

  RM-336: while an export is being written the page asks again every few
  seconds for the list alone, so it turns Ready without a manual refresh,
  and stops asking once nothing is pending.

  🛑 The download is a plain link, not an Inertia visit: it answers with a
  file, which Inertia would try to read as a page.
-->
<script setup>
import { Head, useForm, usePoll } from '@inertiajs/vue3'
import { Download } from '@lucide/vue'
import FormField from '@/Components/FormField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { Button } from '@/Components/ui/button'
import { computed, watch } from 'vue'
import { fill } from '@/messages.js'

const props = defineProps({
  exports: { type: Array, default: () => [] },
  // Whether this installation's mail leaves it, so an email can be promised.
  mailed: { type: Boolean, default: false },
  t: { type: Object, required: true },
})

const intro = computed(
  () => `${props.t.intro} ${props.mailed ? props.t.mailed : props.t.not_mailed}`,
)

/* Five seconds: an export of a small log is written in about that. */
const POLL_MS = 5000
const poll = usePoll(POLL_MS, { only: ['exports'] }, { autoStart: false })
const pending = computed(() => props.exports.some((item) => item.state === 'pending'))

watch(pending, (now) => (now ? poll.start() : poll.stop()), { immediate: true })

/* How each export's state looks. The sentence beside it says the same in words. */
const TONES = { ready: 'success', failed: 'danger' }

const form = useForm({ from: '', to: '' })
const ask = () => form.post('/installation/audit-export', { onSuccess: () => form.reset() })
</script>

<template>
  <Head :title="t.title" />

  <PageBody width="narrow">
    <PageHeader :title="t.title" :intro="intro" />

    <PagePanel :title="t.request">
      <form class="flex flex-col gap-4" @submit.prevent="ask">
        <div class="flex flex-wrap items-start gap-4">
          <FormField
            v-model="form.from"
            class="min-w-0 flex-[1_1_11rem]"
            :label="t.from"
            name="from"
            type="date"
            :error="form.errors.from"
          />
          <FormField
            v-model="form.to"
            class="min-w-0 flex-[1_1_11rem]"
            :label="t.to"
            name="to"
            type="date"
            :error="form.errors.to"
          />
        </div>
        <p class="text-muted-foreground text-sm">{{ t.range_help }}</p>
        <div>
          <Button type="submit" :disabled="form.processing">{{ t.submit }}</Button>
        </div>
      </form>
    </PagePanel>

    <PagePanel :title="t.held" flush>
      <p v-if="exports.length === 0" class="text-muted-foreground p-5 text-sm">{{ t.none }}</p>

      <ul v-else class="divide-y">
        <li
          v-for="item in exports"
          :key="item.id"
          class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-5 py-3 text-sm"
        >
          <span class="flex min-w-0 flex-col gap-1">
            <span class="flex flex-wrap items-center gap-2">
              <StatusBadge :tone="TONES[item.state] ?? 'info'" :data-export-state="item.state">
                {{ t.states?.[item.state] ?? item.state }}
              </StatusBadge>
              <span>{{ fill(t[`state_${item.state}`], { at: item.at }) }}</span>
            </span>
            <span v-if="item.state === 'ready'" class="text-muted-foreground">
              {{ fill(t.details, { bytes: item.bytes.toLocaleString(), expires: item.expires }) }}
            </span>
          </span>
          <Button v-if="item.state === 'ready'" as-child variant="outline" size="sm">
            <a
              :href="`/installation/audit-export/${item.id}`"
              :aria-label="fill(t.download_label, { at: item.at })"
            >
              <Download aria-hidden="true" />
              {{ t.download }}
            </a>
          </Button>
        </li>
      </ul>
    </PagePanel>
  </PageBody>
</template>
