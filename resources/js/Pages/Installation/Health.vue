<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The installation's health: every check `docup:doctor` runs, run when the
  page is opened (§8.1.9, RM-321). `HealthController` decides who
  gets here and puts failures first.

  RM-335: each row leads with what the check is for and, when it is not
  passing, what to do, in plain words from the message file. The command's own
  text, written for an operator at a terminal, is kept under "Technical
  details" for whoever supports the installation.
-->
<script setup>
import { Head, router } from '@inertiajs/vue3'
import { RefreshCw } from '@lucide/vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { Button } from '@/Components/ui/button'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'
import { ref } from 'vue'

const props = defineProps({
  checks: { type: Array, default: () => [] },
  counts: { type: Object, default: () => ({ fail: 0, warn: 0, pass: 0 }) },
  checked_at: { type: String, default: '' },
  t: { type: Object, required: true },
})

/* How each result looks. The word beside the icon says the same. */
const TONES = { fail: 'danger', warn: 'warning', pending: 'neutral', pass: 'success' }

/*
 * Every check runs inside the request, so a press takes a while. The button
 * says it is working and takes no second press, and the time below is a
 * live region, so the end is heard as well as seen (RM-785, B39-14).
 */
const checking = ref(false)
const again = () => {
  if (checking.value) return
  checking.value = true
  router.reload({
    only: ['checks', 'counts', 'checked_at'],
    onFinish: () => (checking.value = false),
  })
}

/* RM-335: a check added later without an explanation still says something true. */
const about = (row) => props.t.explain?.[row.key]?.about ?? props.t.unexplained
</script>

<template>
  <Head :title="t.title" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro">
      <Button
        type="button"
        variant="outline"
        data-health-again
        :disabled="checking"
        :aria-busy="checking ? 'true' : undefined"
        @click="again"
      >
        <RefreshCw aria-hidden="true" :class="checking ? 'motion-safe:animate-spin' : undefined" />
        {{ t.again }}
      </Button>
    </PageHeader>

    <PagePanel :title="t.summary">
      <dl class="grid gap-4 sm:grid-cols-3" data-testid="health-summary">
        <div class="flex flex-col gap-1">
          <dt class="text-muted-foreground text-sm">{{ t.failing }}</dt>
          <dd>
            <StatusBadge :tone="counts.fail ? 'danger' : 'neutral'" data-count="fail">
              {{ counts.fail }}
            </StatusBadge>
          </dd>
        </div>
        <div class="flex flex-col gap-1">
          <dt class="text-muted-foreground text-sm">{{ t.warnings }}</dt>
          <dd>
            <StatusBadge :tone="counts.warn ? 'warning' : 'neutral'" data-count="warn">
              {{ counts.warn }}
            </StatusBadge>
          </dd>
        </div>
        <div class="flex flex-col gap-1">
          <dt class="text-muted-foreground text-sm">{{ t.passing }}</dt>
          <dd>
            <StatusBadge tone="success" data-count="pass">{{ counts.pass }}</StatusBadge>
          </dd>
        </div>
      </dl>
      <p role="status" class="text-muted-foreground mt-4 text-sm" data-testid="health-checked-at">
        {{ fill(t.checked_at, { at: checked_at }) }}
      </p>
    </PagePanel>

    <PageNotice v-if="counts.fail === 0 && counts.warn === 0" tone="success">
      {{ t.all_pass }}
    </PageNotice>

    <PagePanel :title="t.checks" flush>
      <Table :label="t.checks" class="min-w-[40rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[9rem]">{{ t.col_status }}</th>
            <th scope="col" class="w-[24%]">{{ t.col_check }}</th>
            <th scope="col">{{ t.col_detail }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in checks" :key="row.check" :data-check-status="row.status">
            <td class="align-top">
              <StatusBadge :tone="TONES[row.status] ?? 'neutral'">
                {{ t.states?.[row.status] ?? row.status }}
              </StatusBadge>
            </td>
            <th scope="row" class="align-top font-semibold" lang="en">{{ row.check }}</th>
            <td class="align-top break-words">
              <p data-check-about>{{ about(row) }}</p>
              <p v-if="row.status === 'fail' || row.status === 'warn'" class="mt-2" data-check-fix>
                <strong>{{ t.fix }}</strong> {{ t.explain?.[row.key]?.fix }}
              </p>
              <details class="text-muted-foreground mt-2 text-sm" data-check-detail>
                <summary
                  class="cursor-pointer underline-offset-4 hover:underline"
                  :aria-label="fill(t.details_label, { check: row.check })"
                >
                  {{ t.details }}
                </summary>
                <p class="mt-1" lang="en">{{ row.detail }}</p>
              </details>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>
  </PageBody>
</template>
