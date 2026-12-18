<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The installation's health: every check `docup:doctor` runs, run when the
  page is opened (§8.1.9, RM-321). `HealthController` decides who
  gets here and puts failures first. The rows are the command's own text, so
  they read the same here as in the terminal.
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

defineProps({
  checks: { type: Array, default: () => [] },
  counts: { type: Object, default: () => ({ fail: 0, warn: 0, pass: 0 }) },
  checked_at: { type: String, default: '' },
  t: { type: Object, required: true },
})

/* How each result looks. The word beside the icon says the same. */
const TONES = { fail: 'danger', warn: 'warning', pending: 'neutral', pass: 'success' }

const again = () => router.reload({ only: ['checks', 'counts', 'checked_at'] })
</script>

<template>
  <Head :title="t.title" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro">
      <Button type="button" variant="outline" data-health-again @click="again">
        <RefreshCw aria-hidden="true" />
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
      <p class="text-muted-foreground mt-4 text-sm">{{ fill(t.checked_at, { at: checked_at }) }}</p>
    </PagePanel>

    <PageNotice v-if="counts.fail === 0 && counts.warn === 0" tone="success">
      {{ t.all_pass }}
    </PageNotice>

    <PagePanel :title="t.checks" :intro="t.english" flush>
      <Table :label="t.checks" class="min-w-[48rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[9rem]">{{ t.col_status }}</th>
            <th scope="col" class="w-[22%]">{{ t.col_check }}</th>
            <th scope="col">{{ t.col_detail }}</th>
            <th scope="col" class="w-[9rem]">{{ t.col_ref }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in checks" :key="row.check" :data-check-status="row.status">
            <td>
              <StatusBadge :tone="TONES[row.status] ?? 'neutral'">
                {{ t.states?.[row.status] ?? row.status }}
              </StatusBadge>
            </td>
            <th scope="row" class="font-semibold" lang="en">{{ row.check }}</th>
            <td class="break-words" lang="en">{{ row.detail }}</td>
            <td class="text-muted-foreground font-mono text-sm">{{ row.ref }}</td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>
  </PageBody>
</template>
