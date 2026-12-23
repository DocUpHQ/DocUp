<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { computed, reactive } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import CheckField from '@/Components/CheckField.vue'
import CodedText from '@/Components/CodedText.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import { Button } from '@/Components/ui/button'
import { Card } from '@/Components/ui/card'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  project: { type: Object, required: true },
  nav: { type: Object, required: true },

  // 🛑 SPEC 8.17.1's two switches, plus the installation switch they sit under.
  // The installation one is reported and is NOT editable here: a project admin
  // who turns their own switch on and sees nothing needs to know the operator
  // has not enabled measurement at all, or the only available conclusion is
  // that the feature is broken.
  settings: { type: Object, required: true },

  window: { type: Object, required: true },

  // 🛑 SPEC 8.17.5's threshold, and the count it withheld. A short list that
  // does not say it is short reads as an empty one, and the next thing an
  // operator looks for is the setting that turns the threshold off.
  k_anonymity: { type: Number, required: true },
  suppressed_queries: { type: Number, default: 0 },
  suppressed_agent_queries: { type: Number, default: 0 },

  traffic: { type: Array, default: () => [] },
  pages: { type: Array, default: () => [] },

  // SPEC 8.17.8's per-domain breakdown.
  domains: { type: Array, default: () => [] },

  queries: { type: Array, default: () => [] },
  // SPEC 8.24.14: what AI agents searched for, under the same threshold.
  agent_queries: { type: Array, default: () => [] },
  feedback: { type: Array, default: () => [] },
  broken_links: { type: Array, default: () => [] },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

const form = reactive({
  analytics_enabled: props.settings.analytics_enabled,
  broken_link_reports_enabled: props.settings.broken_link_reports_enabled,
})

const totals = computed(() => ({
  views: props.traffic.reduce((sum, row) => sum + row.views, 0),
  // 🛑 NOT summed. Unique visitors per day do not add up to unique visitors
  // over a window — the same reader on Monday and Tuesday is one visitor and
  // two rows — and a page that summed them would overstate reach by however
  // often readers come back. The honest figure for a window is the busiest
  // single day, labelled as such.
  busiestDay: props.traffic.reduce(
    (best, row) => (row.visitors > (best?.visitors ?? -1) ? row : best),
    null,
  ),
}))

// The tallest bar, so the sparkline scales to the data rather than to a guess.
const peak = computed(() => Math.max(1, ...props.traffic.map((row) => row.views)))

const measuring = computed(() => props.settings.installation_enabled && form.analytics_enabled)

// 🛑 PATCH to this page's own path, which is the same URL the GET came from —
// `routes/web.php` registers both verbs on `projects/{project}/analytics`. Not
// a route name assembled here: the organisation and project segments are
// already in the address bar, and rebuilding them in JavaScript is how a page
// ends up PATCHing a different tenant's project after a slug rename.
function save() {
  router.patch(window.location.pathname, { ...form }, { preserveScroll: true })
}
</script>

<template>
  <Head :title="`${t.title} — ${project.name}`" />

  <ProjectFrame :nav="nav" />

  <PageBody>
    <PageHeader :title="t.title" :intro="`${t.intro_before} ${project.name}${t.intro_after}`" />

    <!-- ──────────────────────────────────────── SPEC 8.17.1's two switches -->
    <PagePanel :title="t.measurement" data-testid="analytics-settings">
      <PageNotice
        v-if="!settings.installation_enabled"
        tone="warning"
        role="note"
        class="mb-5 [&_code]:font-mono"
        data-testid="installation-disabled"
      >
        <CodedText :text="t.installation_off" />
      </PageNotice>

      <form class="flex flex-col gap-4" @submit.prevent="save">
        <CheckField
          v-model="form.analytics_enabled"
          :help="
            (settings.consent_mode === 'required'
              ? t.record_views_required
              : t.record_views_assumed
            ).replaceAll('`', '')
          "
        >
          {{ t.record_views }}
        </CheckField>

        <CheckField v-model="form.broken_link_reports_enabled" :help="t.record_broken_help">
          {{ t.record_broken }}
        </CheckField>

        <div>
          <Button type="submit" data-testid="save-analytics">{{ t.save }}</Button>
        </div>
      </form>
    </PagePanel>

    <template v-if="measuring">
      <!-- ─────────────────────────────────────────────────────── the window -->
      <PagePanel :title="t.traffic" data-testid="analytics-window">
        <template #intro>
          {{
            fill(t.window, {
              from: window.from,
              to: window.to,
              retention: window.retention_days,
            })
          }}
        </template>
        <template #action>
          <nav class="flex flex-wrap gap-2" :aria-label="t.window_label">
            <Button
              v-for="option in window.options"
              :key="option"
              as-child
              size="sm"
              :variant="option === window.days ? 'default' : 'outline'"
            >
              <a
                :href="`?days=${option}`"
                :aria-current="option === window.days ? 'true' : undefined"
                >{{ fill(t.days, { days: option }) }}</a
              >
            </Button>
          </nav>
        </template>

        <dl class="grid gap-4 sm:grid-cols-2">
          <Card class="gap-1 p-4 shadow-none">
            <dt class="text-muted-foreground text-sm font-semibold">{{ t.views }}</dt>
            <dd class="text-3xl leading-tight font-bold tabular-nums" data-testid="total-views">
              {{ totals.views }}
            </dd>
          </Card>
          <Card class="gap-1 p-4 shadow-none">
            <dt class="text-muted-foreground text-sm font-semibold">{{ t.busiest_day }}</dt>
            <dd class="text-3xl leading-tight font-bold tabular-nums" data-testid="busiest-day">
              {{ totals.busiestDay ? totals.busiestDay.visitors : 0 }}
              <span v-if="totals.busiestDay" class="text-muted-foreground text-sm font-normal">
                {{ fill(t.on_day, { day: totals.busiestDay.day }) }}
              </span>
            </dd>
          </Card>
        </dl>

        <!--
          A bar per day. 🛑 Not a summed "unique visitors" figure: see the
          computed property for why that number cannot be added up.
        -->
        <template v-if="traffic.length">
          <!-- A picture of the table under it, so it is hidden from a screen
               reader and nothing is only in it. -->
          <div
            aria-hidden="true"
            class="mt-5 flex h-28 items-end gap-0.5 border-b"
            data-testid="traffic-bars"
          >
            <div
              v-for="row in traffic"
              :key="row.day"
              class="bg-primary flex-1 rounded-t-sm"
              :style="{ height: `${Math.max(2, (row.views / peak) * 100)}%` }"
            />
          </div>

          <details class="mt-3 text-sm" data-testid="traffic-days">
            <summary
              class="text-primary focus-visible:outline-ring inline-flex min-h-11 cursor-pointer items-center font-semibold focus-visible:outline-2 focus-visible:outline-offset-2"
            >
              {{ t.daily }}
            </summary>
            <div class="mt-1 rounded-md border">
              <Table :label="t.daily">
                <thead>
                  <tr>
                    <th scope="col">{{ t.col_day }}</th>
                    <th scope="col" class="text-right">{{ t.col_views }}</th>
                    <th scope="col" class="text-right">{{ t.col_visitors }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="row in traffic" :key="row.day">
                    <td>{{ row.day }}</td>
                    <td class="text-right tabular-nums">{{ row.views }}</td>
                    <td class="text-right tabular-nums">{{ row.visitors }}</td>
                  </tr>
                </tbody>
              </Table>
            </div>
          </details>
        </template>

        <p v-else class="text-muted-foreground mt-5 text-sm">{{ t.nothing_yet }}</p>
      </PagePanel>

      <div class="grid items-start gap-6 xl:grid-cols-2">
        <!-- ───────────────────────────────── SPEC 8.17.8's per-domain figures -->
        <PagePanel
          v-if="domains.length"
          :title="t.by_domain"
          :intro="t.by_domain_intro"
          flush
          data-testid="analytics-domains"
        >
          <Table :label="t.by_domain" class="min-w-[26rem]">
            <thead>
              <tr>
                <th scope="col">{{ t.col_host }}</th>
                <th scope="col" class="text-right">{{ t.col_views }}</th>
                <th scope="col" class="text-right">{{ t.col_visitor_days }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in domains" :key="row.host">
                <td class="break-all">{{ row.host }}</td>
                <td class="text-right tabular-nums">{{ row.views }}</td>
                <td class="text-right tabular-nums">{{ row.visitor_days }}</td>
              </tr>
            </tbody>
          </Table>
          <p class="text-muted-foreground border-t px-5 py-3 text-xs">{{ t.visitor_days_note }}</p>
        </PagePanel>

        <!-- ───────────────────────────────────────────────────── top pages -->
        <PagePanel v-if="pages.length" :title="t.pages" flush data-testid="analytics-pages">
          <Table :label="t.pages" class="min-w-[26rem]">
            <thead>
              <tr>
                <th scope="col">{{ t.col_path }}</th>
                <th scope="col" class="text-right">{{ t.col_views }}</th>
                <th scope="col" class="text-right">{{ t.col_visitor_days }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in pages" :key="row.path">
                <td class="font-mono text-xs break-all">{{ row.path }}</td>
                <td class="text-right tabular-nums">{{ row.views }}</td>
                <td class="text-right tabular-nums">{{ row.visitor_days }}</td>
              </tr>
            </tbody>
          </Table>
          <p class="text-muted-foreground border-t px-5 py-3 text-xs">{{ t.visitor_days_note }}</p>
        </PagePanel>
      </div>

      <!-- ─────────────────────────────── SPEC 8.17.5's k-anonymous queries -->
      <PagePanel
        :title="t.searches"
        :intro="`${t.searches_intro_before} ${k_anonymity} ${t.searches_intro_after}`"
        flush
        data-testid="analytics-queries"
      >
        <template v-if="queries.length">
          <p class="text-muted-foreground border-b px-5 py-3 text-xs">{{ t.peak_note }}</p>
          <Table :label="t.searches" class="min-w-[32rem]">
            <thead>
              <tr>
                <th scope="col">{{ t.col_query }}</th>
                <th scope="col" class="text-right">{{ t.col_searches }}</th>
                <th scope="col" class="text-right">{{ t.col_peak }}</th>
                <th scope="col" class="text-right">{{ t.col_no_results }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in queries" :key="row.query">
                <td class="break-words">{{ row.query }}</td>
                <td class="text-right tabular-nums">{{ row.searches }}</td>
                <td class="text-right tabular-nums">{{ row.peak_daily_visitors }}</td>
                <td
                  class="text-right tabular-nums"
                  :class="row.zero_result_searches ? 'text-warning font-semibold' : ''"
                >
                  {{ row.zero_result_searches }}
                </td>
              </tr>
            </tbody>
          </Table>
        </template>

        <p v-else class="text-muted-foreground p-5 text-sm">
          {{ fill(t.no_queries, { k: k_anonymity }) }}
        </p>

        <p
          v-if="suppressed_queries > 0"
          class="text-muted-foreground border-t px-5 py-3 text-xs"
          data-testid="suppressed-queries"
        >
          {{
            fill(suppressed_queries === 1 ? t.suppressed_one : t.suppressed_many, {
              count: suppressed_queries,
              k: k_anonymity,
            })
          }}
        </p>
      </PagePanel>

      <!-- ─────────────── SPEC 8.24.14: what AI agents looked for, and missed -->
      <PagePanel
        :title="t.agent_searches"
        :intro="fill(t.agent_searches_intro, { k: k_anonymity })"
        flush
        data-testid="analytics-agent-queries"
      >
        <Table v-if="agent_queries.length" :label="t.agent_searches" class="min-w-[32rem]">
          <thead>
            <tr>
              <th scope="col">{{ t.col_query }}</th>
              <th scope="col" class="text-right">{{ t.col_searches }}</th>
              <th scope="col" class="text-right">{{ t.col_peak_people }}</th>
              <th scope="col" class="text-right">{{ t.col_no_results }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in agent_queries" :key="row.query">
              <td class="break-words">{{ row.query }}</td>
              <td class="text-right tabular-nums">{{ row.searches }}</td>
              <td class="text-right tabular-nums">{{ row.peak_daily_visitors }}</td>
              <td
                class="text-right tabular-nums"
                :class="row.zero_result_searches ? 'text-warning font-semibold' : ''"
              >
                {{ row.zero_result_searches }}
              </td>
            </tr>
          </tbody>
        </Table>

        <p v-else class="text-muted-foreground p-5 text-sm">
          {{ fill(t.no_agent_queries, { k: k_anonymity }) }}
        </p>

        <p
          v-if="suppressed_agent_queries > 0"
          class="text-muted-foreground border-t px-5 py-3 text-xs"
          data-testid="suppressed-agent-queries"
        >
          {{
            fill(suppressed_agent_queries === 1 ? t.suppressed_one : t.suppressed_many, {
              count: suppressed_agent_queries,
              k: k_anonymity,
            })
          }}
        </p>
      </PagePanel>

      <!-- ───────────────────────── SPEC 8.17.7's "was this page helpful" -->
      <PagePanel
        v-if="feedback.length"
        :title="t.feedback"
        :intro="t.feedback_intro"
        flush
        data-testid="analytics-feedback"
      >
        <Table :label="t.feedback" class="min-w-[26rem]">
          <thead>
            <tr>
              <th scope="col">{{ t.col_path }}</th>
              <th scope="col" class="text-right">{{ t.col_helpful }}</th>
              <th scope="col" class="text-right">{{ t.col_unhelpful }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in feedback" :key="row.path">
              <td class="font-mono text-xs break-all">{{ row.path }}</td>
              <td class="text-right tabular-nums">{{ row.helpful }}</td>
              <td class="text-right font-semibold tabular-nums">{{ row.unhelpful }}</td>
            </tr>
          </tbody>
        </Table>
      </PagePanel>
    </template>

    <!-- ──────────────── SPEC 8.17.7's broken links, on their own switch -->
    <PagePanel
      v-if="settings.broken_link_reports_enabled && broken_links.length"
      :title="t.broken_links"
      :intro="t.broken_intro"
      flush
      data-testid="analytics-broken-links"
    >
      <Table :label="t.broken_links" class="min-w-[32rem]">
        <thead>
          <tr>
            <th scope="col">{{ t.col_missing }}</th>
            <th scope="col">{{ t.col_linked_from }}</th>
            <th scope="col" class="text-right">{{ t.col_hits }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in broken_links" :key="`${row.path}:${row.referer}`">
            <td class="font-mono text-xs break-all">{{ row.path }}</td>
            <td class="font-mono text-xs break-all">{{ row.referer ?? '—' }}</td>
            <td class="text-right tabular-nums">{{ row.hits }}</td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>
  </PageBody>
</template>
