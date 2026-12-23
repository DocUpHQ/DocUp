<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The organisation's audit log, newest first (§8.22.5, §17 P48 D3; RM-320).

  - Read-only: the chain cannot be changed, and nothing here offers to.
  - Filtered by day and by action, in the address, so a view can be kept and
    sent to somebody else.
  - An event's detail is shown on request, in full, never cut.
-->
<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { ChevronRight } from '@lucide/vue'
import { computed, reactive } from 'vue'
import FormField from '@/Components/FormField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import { Button } from '@/Components/ui/button'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  events: { type: Array, required: true },
  filters: { type: Object, required: true },
  older: { type: Number, default: null },
  // True on any page but the newest, which then offers the way back to it.
  paged: { type: Boolean, default: false },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})

const base = `/o/${props.organisation.slug}/audit`

const chosen = reactive({ ...props.filters })

/*
 * WCAG 3.3.1: a filter the server refuses is named at its field, and what was
 * typed stays. It went back to the unfiltered list without a word, which is
 * easy to take for the answer (RM-785, B39-10).
 */
const errors = computed(() => usePage().props.errors ?? {})

// Only what is filled in goes in the address.
const query = (extra = {}) =>
  Object.fromEntries(
    Object.entries({ ...props.filters, ...extra }).filter(
      ([, value]) => value !== '' && value !== null,
    ),
  )

function apply() {
  router.get(base, Object.fromEntries(Object.entries(chosen).filter(([, value]) => value !== '')), {
    preserveScroll: true,
    preserveState: 'errors',
  })
}

const href = (extra = {}) => {
  const search = new URLSearchParams(query(extra)).toString()

  return search ? `${base}?${search}` : base
}

const who = (event) =>
  event.actor_type === 'user'
    ? (event.actor ?? props.t.someone)
    : (props.t.actor_types?.[event.actor_type] ?? event.actor_type)

const when = (value) => new Date(`${value.replace(' ', 'T')}Z`).toLocaleString()
</script>

<template>
  <Head :title="t.title" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro" />

    <PagePanel :title="t.filters">
      <form
        class="grid gap-4 sm:grid-cols-[12rem_12rem_minmax(0,24rem)] sm:items-start"
        role="search"
        :aria-label="t.filters"
        data-testid="audit-filters"
        @submit.prevent="apply"
      >
        <FormField
          v-model="chosen.from"
          name="from"
          type="date"
          :label="t.from"
          :error="errors.from"
        />
        <FormField v-model="chosen.to" name="to" type="date" :label="t.to" :error="errors.to" />
        <FormField
          v-model="chosen.action"
          name="action"
          :label="t.action"
          :help="t.action_help"
          :error="errors.action"
          maxlength="64"
        />
        <div class="flex flex-wrap gap-2 sm:col-span-3">
          <Button type="submit">{{ t.apply }}</Button>
          <Button variant="outline" as-child>
            <Link :href="base" data-audit-clear>{{ t.clear }}</Link>
          </Button>
        </div>
      </form>
    </PagePanel>

    <PagePanel :title="t.list" flush>
      <p v-if="events.length === 0" class="text-muted-foreground p-5" role="status">
        {{ t.empty }}
      </p>

      <Table v-else :label="t.list" class="min-w-[48rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[18%]">{{ t.col_when }}</th>
            <th scope="col" class="w-[20%]">{{ t.col_who }}</th>
            <th scope="col" class="w-[24%]">{{ t.col_action }}</th>
            <th scope="col" class="w-[14%]">{{ t.col_subject }}</th>
            <th scope="col" class="w-[24%]">{{ t.col_detail }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="event in events" :key="event.sequence" :data-audit-event="event.sequence">
            <td>
              <time :datetime="`${event.occurred_at.replace(' ', 'T')}Z`">{{
                when(event.occurred_at)
              }}</time>
            </td>
            <td>{{ who(event) }}</td>
            <th scope="row">
              <code class="font-mono text-sm break-all">{{ event.action }}</code>
              <span v-if="event.reason_code" class="text-muted-foreground block text-sm">
                <code class="font-mono break-all">{{ event.reason_code }}</code>
              </span>
            </th>
            <td>{{ event.subject_type ?? '' }}</td>
            <td>
              <details v-if="event.payload" class="group">
                <summary
                  class="text-primary focus-visible:outline-ring flex min-h-11 cursor-pointer list-none items-center gap-1 rounded-md font-medium underline-offset-4 hover:underline focus-visible:outline-2 [&::-webkit-details-marker]:hidden"
                >
                  <ChevronRight
                    aria-hidden="true"
                    class="size-4 shrink-0 transition-transform group-open:rotate-90"
                  />
                  {{ fill(t.details, { sequence: event.sequence }) }}
                </summary>
                <pre
                  class="bg-muted mt-2 rounded-md p-3 text-xs break-all whitespace-pre-wrap"
                ><code>{{ event.payload }}</code></pre>
              </details>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>

    <nav v-if="older || paged" class="flex flex-wrap gap-2" :aria-label="t.list">
      <Button v-if="paged" variant="outline" as-child>
        <Link :href="href()" data-audit-newest>{{ t.newest }}</Link>
      </Button>
      <Button v-if="older" variant="outline" as-child>
        <Link :href="href({ before: older })" data-audit-older>{{ t.older }}</Link>
      </Button>
    </nav>
  </PageBody>
</template>
