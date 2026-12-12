<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { computed, reactive } from 'vue'
import { router } from '@inertiajs/vue3'

const props = defineProps({
  project: { type: Object, required: true },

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

  traffic: { type: Array, default: () => [] },
  pages: { type: Array, default: () => [] },

  // SPEC 8.17.8's per-domain breakdown.
  domains: { type: Array, default: () => [] },

  queries: { type: Array, default: () => [] },
  feedback: { type: Array, default: () => [] },
  broken_links: { type: Array, default: () => [] },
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
  <main class="mx-auto max-w-4xl p-8">
    <h1 class="text-2xl font-semibold">Analytics</h1>
    <p class="mt-2 text-sm text-gray-600">
      Traffic, search and documentation-quality signals for
      <strong>{{ project.name }}</strong>. Daily rollups keyed by a visitor hash that is re-salted
      every day and never stored with an address — there is no IP, user-agent or cookie column
      anywhere in this schema.
    </p>

    <!-- ──────────────────────────────────────── SPEC 8.17.1's two switches -->
    <section class="mt-8" data-testid="analytics-settings">
      <h2 class="text-lg font-medium">Measurement</h2>

      <p
        v-if="!settings.installation_enabled"
        class="mt-2 rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"
        data-testid="installation-disabled"
      >
        This installation has analytics switched off, so nothing is recorded for any project
        whatever these switches say. An operator turns it on with
        <code>DOCUP_ANALYTICS_ENABLED</code>.
      </p>

      <form class="mt-4 space-y-3" @submit.prevent="save">
        <label class="flex items-start gap-3 text-sm">
          <input v-model="form.analytics_enabled" type="checkbox" class="mt-1" />
          <span>
            <strong>Record page views, searches and page feedback.</strong>
            <span class="block text-gray-600">
              Each of these is keyed by a daily visitor hash. Readers who send
              <code>Sec-GPC: 1</code> or <code>DNT: 1</code> are never recorded, and nothing is sent
              at all until your consent platform sets
              <code v-if="settings.consent_mode === 'required'">window.docupAnalyticsConsent</code>
              <span v-else>— this installation runs in <code>assumed</code> consent mode</span>.
            </span>
          </span>
        </label>

        <label class="flex items-start gap-3 text-sm">
          <input v-model="form.broken_link_reports_enabled" type="checkbox" class="mt-1" />
          <span>
            <strong>Record broken links.</strong>
            <span class="block text-gray-600">
              404s and the page that linked to them. A separate switch because this table holds no
              visitor identifier at all — not a hash, not an address, nothing.
            </span>
          </span>
        </label>

        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1.5 text-sm font-medium text-white"
          data-testid="save-analytics"
        >
          Save
        </button>
      </form>
    </section>

    <template v-if="measuring">
      <!-- ─────────────────────────────────────────────────────── the window -->
      <section class="mt-10" data-testid="analytics-window">
        <div class="flex items-baseline justify-between">
          <h2 class="text-lg font-medium">Traffic</h2>

          <nav class="flex gap-2 text-sm">
            <a
              v-for="option in window.options"
              :key="option"
              :href="`?days=${option}`"
              class="rounded px-2 py-1"
              :class="option === window.days ? 'bg-gray-900 text-white' : 'text-gray-600'"
              >{{ option }} days</a
            >
          </nav>
        </div>

        <p class="mt-1 text-xs text-gray-500">
          {{ window.from }} to {{ window.to }}, UTC days. Rows are kept for
          {{ window.retention_days }} days and then purged.
        </p>

        <dl class="mt-4 grid grid-cols-2 gap-4 text-sm">
          <div class="rounded border p-3">
            <dt class="text-gray-600">Views</dt>
            <dd class="text-2xl font-semibold" data-testid="total-views">{{ totals.views }}</dd>
          </div>
          <div class="rounded border p-3">
            <dt class="text-gray-600">Busiest day, unique visitors</dt>
            <dd class="text-2xl font-semibold" data-testid="busiest-day">
              {{ totals.busiestDay ? totals.busiestDay.visitors : 0 }}
              <span v-if="totals.busiestDay" class="text-sm font-normal text-gray-500">
                on {{ totals.busiestDay.day }}
              </span>
            </dd>
          </div>
        </dl>

        <!--
          A bar per day. 🛑 Not a summed "unique visitors" figure: see the
          computed property for why that number cannot be added up.
        -->
        <ol v-if="traffic.length" class="mt-4 flex h-24 items-end gap-1" data-testid="traffic-bars">
          <li
            v-for="row in traffic"
            :key="row.day"
            class="flex-1 bg-gray-300"
            :style="{ height: `${Math.max(2, (row.views / peak) * 100)}%` }"
            :title="`${row.day}: ${row.views} views, ${row.visitors} visitors`"
          />
        </ol>

        <p v-else class="mt-4 text-sm text-gray-500">Nothing recorded in this window yet.</p>
      </section>

      <!-- ───────────────────────────────── SPEC 8.17.8's per-domain figures -->
      <section v-if="domains.length" class="mt-10" data-testid="analytics-domains">
        <h2 class="text-lg font-medium">By domain</h2>
        <p class="mt-1 text-sm text-gray-600">
          The same documentation served on several hosts, so the figures add up to the project
          rather than hiding inside it.
        </p>

        <table class="mt-3 w-full text-sm">
          <thead class="text-left text-gray-600">
            <tr>
              <th class="py-1">Host</th>
              <th class="py-1 text-right">Views</th>
              <th
                class="py-1 text-right"
                title="Each reader counted once per day they came: visitor identifiers rotate daily, so distinct readers over a window are not knowable."
              >
                Visitor-days
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in domains" :key="row.host" class="border-t">
              <td class="py-1">{{ row.host }}</td>
              <td class="py-1 text-right">{{ row.views }}</td>
              <td class="py-1 text-right">{{ row.visitor_days }}</td>
            </tr>
          </tbody>
        </table>
      </section>

      <!-- ───────────────────────────────────────────────────── top pages -->
      <section v-if="pages.length" class="mt-10" data-testid="analytics-pages">
        <h2 class="text-lg font-medium">Pages</h2>

        <table class="mt-3 w-full text-sm">
          <thead class="text-left text-gray-600">
            <tr>
              <th class="py-1">Path</th>
              <th class="py-1 text-right">Views</th>
              <th
                class="py-1 text-right"
                title="Each reader counted once per day they came: visitor identifiers rotate daily, so distinct readers over a window are not knowable."
              >
                Visitor-days
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in pages" :key="row.path" class="border-t">
              <td class="py-1 font-mono text-xs">{{ row.path }}</td>
              <td class="py-1 text-right">{{ row.views }}</td>
              <td class="py-1 text-right">{{ row.visitor_days }}</td>
            </tr>
          </tbody>
        </table>
      </section>

      <!-- ─────────────────────────────── SPEC 8.17.5's k-anonymous queries -->
      <section class="mt-10" data-testid="analytics-queries">
        <h2 class="text-lg font-medium">Searches</h2>

        <p class="mt-1 text-sm text-gray-600">
          Queries are redacted before they are stored — email addresses, tokens, URLs, addresses and
          long digit runs are replaced with a marker — and a query is never shown unless some single
          day saw it from <strong>{{ k_anonymity }}</strong> or more distinct visitors. The day is
          the boundary because visitor identifiers rotate daily, so the same reader is a different
          identifier tomorrow and a week-long visitor count is not a figure this installation can
          produce.
        </p>

        <table v-if="queries.length" class="mt-3 w-full text-sm">
          <thead class="text-left text-gray-600">
            <tr>
              <th class="py-1">Query</th>
              <th class="py-1 text-right">Searches</th>
              <th
                class="py-1 text-right"
                title="The most distinct visitors this query was seen from on any one day. Visitor identifiers rotate daily, so a total across the window is not knowable."
              >
                Peak visitors/day
              </th>
              <th class="py-1 text-right">No results</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in queries" :key="row.query" class="border-t">
              <td class="py-1">{{ row.query }}</td>
              <td class="py-1 text-right">{{ row.searches }}</td>
              <td class="py-1 text-right">{{ row.peak_daily_visitors }}</td>
              <td
                class="py-1 text-right"
                :class="row.zero_result_searches ? 'font-semibold text-amber-700' : ''"
              >
                {{ row.zero_result_searches }}
              </td>
            </tr>
          </tbody>
        </table>

        <p v-else class="mt-3 text-sm text-gray-500">
          No query has been seen by {{ k_anonymity }} or more distinct visitors on any one day in
          this window.
        </p>

        <p
          v-if="suppressed_queries > 0"
          class="mt-2 text-xs text-gray-500"
          data-testid="suppressed-queries"
        >
          {{ suppressed_queries }} further
          {{ suppressed_queries === 1 ? 'query was' : 'queries were' }} never seen by
          {{ k_anonymity }} or more distinct visitors on any one day, and
          {{ suppressed_queries === 1 ? 'is' : 'are' }} withheld.
        </p>
      </section>

      <!-- ───────────────────────── SPEC 8.17.7's "was this page helpful" -->
      <section v-if="feedback.length" class="mt-10" data-testid="analytics-feedback">
        <h2 class="text-lg font-medium">Page feedback</h2>
        <p class="mt-1 text-sm text-gray-600">
          Worst first. One answer per reader per page per day; a reader who changes their mind
          replaces their answer rather than voting twice.
        </p>

        <table class="mt-3 w-full text-sm">
          <thead class="text-left text-gray-600">
            <tr>
              <th class="py-1">Path</th>
              <th class="py-1 text-right">Helpful</th>
              <th class="py-1 text-right">Not helpful</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in feedback" :key="row.path" class="border-t">
              <td class="py-1 font-mono text-xs">{{ row.path }}</td>
              <td class="py-1 text-right">{{ row.helpful }}</td>
              <td class="py-1 text-right font-semibold">{{ row.unhelpful }}</td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>

    <!-- ──────────────── SPEC 8.17.7's broken links, on their own switch -->
    <section
      v-if="settings.broken_link_reports_enabled && broken_links.length"
      class="mt-10"
      data-testid="analytics-broken-links"
    >
      <h2 class="text-lg font-medium">Broken links</h2>
      <p class="mt-1 text-sm text-gray-600">
        A 404, and the page that still points at it. Query strings and fragments are stripped from
        the referrer before it is stored.
      </p>

      <table class="mt-3 w-full text-sm">
        <thead class="text-left text-gray-600">
          <tr>
            <th class="py-1">Missing path</th>
            <th class="py-1">Linked from</th>
            <th class="py-1 text-right">Hits</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in broken_links" :key="`${row.path}:${row.referer}`" class="border-t">
            <td class="py-1 font-mono text-xs">{{ row.path }}</td>
            <td class="py-1 font-mono text-xs">{{ row.referer ?? '—' }}</td>
            <td class="py-1 text-right">{{ row.hits }}</td>
          </tr>
        </tbody>
      </table>
    </section>
  </main>
</template>
