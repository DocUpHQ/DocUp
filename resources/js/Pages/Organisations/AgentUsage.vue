<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  How much AI agents read of an organisation's documentation (SPEC 8.24.14):
  through which application, for whom, in which project and with which tool.

  Counts only. 🛑 What an agent asked is never here: the hourly rollup holds no
  query, and a project's Analytics page shows agents' searches only once
  enough different people made them (SPEC 8.17.5).
-->
<script setup>
import { Head, Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import { Button } from '@/Components/ui/button'
import { Card } from '@/Components/ui/card'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  // App\Mcp\AgentUsageReport::forOrganisation(), as API v3 answers it.
  usage: { type: Object, required: true },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})

const count = (value) => value.toLocaleString()

// Decimal units: 1 kB is 1000 bytes.
function size(bytes) {
  const units = ['B', 'kB', 'MB', 'GB', 'TB']
  const step = Math.min(units.length - 1, bytes < 1000 ? 0 : Math.floor(Math.log10(bytes) / 3))
  const value = bytes / 1000 ** step
  return `${value.toLocaleString(undefined, { maximumFractionDigits: step ? 1 : 0 })} ${units[step]}`
}

const totals = computed(() => [
  { key: 'calls', label: props.t.calls, value: count(props.usage.totals.calls) },
  { key: 'results', label: props.t.results, value: count(props.usage.totals.results) },
  { key: 'bytes', label: props.t.sent, value: size(props.usage.totals.bytes) },
  { key: 'refusals', label: props.t.refusals, value: count(props.usage.totals.refusals) },
])

// Each breakdown is the same table with another first column.
const breakdowns = computed(() => [
  {
    key: 'clients',
    title: props.t.by_client,
    column: props.t.col_client,
    rows: props.usage.clients.map((row) => ({
      ...row,
      name: row.client ?? props.t.without_client[row.via],
      detail: row.host,
    })),
  },
  {
    key: 'readers',
    title: props.t.by_reader,
    column: props.t.col_reader,
    rows: props.usage.readers.map((row) => ({
      ...row,
      name: row.reader ?? props.t.unnamed[row.kind],
      detail: row.kind === 'reader_token' && row.reader ? props.t.a_token : null,
    })),
  },
  {
    key: 'projects',
    title: props.t.by_project,
    column: props.t.col_project,
    rows: props.usage.projects.map((row) => ({ ...row, name: row.name ?? props.t.no_project })),
  },
  {
    key: 'tools',
    title: props.t.by_tool,
    column: props.t.col_tool,
    rows: props.usage.tools.map((row) => ({ ...row, name: props.t.tools[row.tool] ?? row.tool })),
  },
  {
    key: 'days',
    title: props.t.by_day,
    column: props.t.col_day,
    rows: props.usage.days.map((row) => ({ ...row, name: row.day })),
  },
])
</script>

<template>
  <Head>
    <title>{{ t.title }}</title>
  </Head>

  <PageBody>
    <PageHeader :title="t.title" :intro="fill(t.intro, { organisation: organisation.name })">
      <Button as-child variant="outline">
        <Link :href="`/o/${organisation.slug}/agents`">{{ t.back }}</Link>
      </Button>
    </PageHeader>

    <PagePanel :title="t.totals" data-testid="agent-usage-totals">
      <template #intro>{{
        fill(t.window, {
          from: usage.window.from,
          to: usage.window.to,
          retention: usage.window.retention_days,
        })
      }}</template>
      <template #action>
        <nav class="flex flex-wrap gap-2" :aria-label="t.window_label">
          <Button
            v-for="option in usage.window.options"
            :key="option"
            as-child
            size="sm"
            :variant="option === usage.window.days ? 'default' : 'outline'"
          >
            <Link
              :href="`/o/${organisation.slug}/agents/usage?days=${option}`"
              :aria-current="option === usage.window.days ? 'true' : undefined"
              >{{ fill(t.days, { days: option }) }}</Link
            >
          </Button>
        </nav>
      </template>

      <dl class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Card v-for="total in totals" :key="total.key" class="gap-1 p-4 shadow-none">
          <dt class="text-muted-foreground text-sm font-semibold">{{ total.label }}</dt>
          <dd
            class="text-3xl leading-tight font-bold tabular-nums"
            :data-testid="`total-${total.key}`"
          >
            {{ total.value }}
          </dd>
        </Card>
      </dl>
      <p class="text-muted-foreground mt-4 text-sm">{{ t.refusals_note }}</p>
      <p class="text-muted-foreground mt-1 text-sm" data-testid="agent-limits">
        {{
          fill(t.limits, {
            person: count(usage.limits.per_principal),
            application: count(usage.limits.per_client),
          })
        }}
      </p>
      <p v-if="!usage.totals.calls" class="mt-4 text-sm" data-testid="no-usage">{{ t.none }}</p>
    </PagePanel>

    <template v-if="usage.totals.calls">
      <PagePanel
        v-for="breakdown in breakdowns"
        :key="breakdown.key"
        :title="breakdown.title"
        flush
        :data-testid="`usage-${breakdown.key}`"
      >
        <Table :label="breakdown.title" class="min-w-[36rem]">
          <thead>
            <tr>
              <th scope="col">{{ breakdown.column }}</th>
              <th scope="col" class="text-right">{{ t.calls }}</th>
              <th scope="col" class="text-right">{{ t.results }}</th>
              <th scope="col" class="text-right">{{ t.sent }}</th>
              <th scope="col" class="text-right">{{ t.refusals }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, index) in breakdown.rows" :key="index">
              <td class="break-words">
                {{ row.name }}
                <span v-if="row.detail" class="text-muted-foreground block text-xs break-all">{{
                  row.detail
                }}</span>
              </td>
              <td class="text-right tabular-nums">{{ count(row.calls) }}</td>
              <td class="text-right tabular-nums">{{ count(row.results) }}</td>
              <td class="text-right whitespace-nowrap tabular-nums">{{ size(row.bytes) }}</td>
              <td class="text-right tabular-nums">{{ count(row.refusals) }}</td>
            </tr>
          </tbody>
        </Table>
      </PagePanel>
    </template>
  </PageBody>
</template>
