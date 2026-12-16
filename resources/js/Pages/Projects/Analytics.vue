<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { computed, reactive } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import CodedText from '../../Components/CodedText.vue'
import { fill } from '../../messages.js'
import ProjectNav from '../../Components/ProjectNav.vue'
import ScrollTable from '../../Components/ScrollTable.vue'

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

  traffic: { type: Array, default: () => [] },
  pages: { type: Array, default: () => [] },

  // SPEC 8.17.8's per-domain breakdown.
  domains: { type: Array, default: () => [] },

  queries: { type: Array, default: () => [] },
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

  <ProjectNav :nav="nav" />

  <main class="mx-auto max-w-4xl p-8">
    <h1 class="text-2xl font-semibold">{{ t.title }}</h1>
    <p class="mt-2 text-sm text-gray-600">
      {{ t.intro_before }} <strong>{{ project.name }}</strong>{{ t.intro_after }}
    </p>

    <!-- ──────────────────────────────────────── SPEC 8.17.1's two switches -->
    <section class="mt-8" data-testid="analytics-settings">
      <h2 class="text-lg font-medium">{{ t.measurement }}</h2>

      <p
        v-if="!settings.installation_enabled"
        class="mt-2 rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"
        data-testid="installation-disabled"
      >
        <CodedText :text="t.installation_off" />
      </p>

      <form class="mt-4 space-y-3" @submit.prevent="save">
        <label class="flex items-start gap-3 text-sm">
          <input v-model="form.analytics_enabled" type="checkbox" class="mt-1" />
          <span>
            <strong>{{ t.record_views }}</strong>
            <span class="block text-gray-600">
              <CodedText
                :text="
                  settings.consent_mode === 'required'
                    ? t.record_views_required
                    : t.record_views_assumed
                "
              />
            </span>
          </span>
        </label>

        <label class="flex items-start gap-3 text-sm">
          <input v-model="form.broken_link_reports_enabled" type="checkbox" class="mt-1" />
          <span>
            <strong>{{ t.record_broken }}</strong>
            <span class="block text-gray-600">
              {{ t.record_broken_help }}
            </span>
          </span>
        </label>

        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1.5 text-sm font-medium text-white"
          data-testid="save-analytics"
        >
          {{ t.save }}
        </button>
      </form>
    </section>

    <template v-if="measuring">
      <!-- ─────────────────────────────────────────────────────── the window -->
      <section class="mt-10" data-testid="analytics-window">
        <div class="flex items-baseline justify-between">
          <h2 class="text-lg font-medium">{{ t.traffic }}</h2>

          <nav class="flex gap-2 text-sm" :aria-label="t.window_label">
            <a
              v-for="option in window.options"
              :key="option"
              :href="`?days=${option}`"
              :aria-current="option === window.days ? 'true' : undefined"
              class="rounded px-2 py-1"
              :class="option === window.days ? 'bg-gray-900 text-white' : 'text-gray-600'"
              >{{ fill(t.days, { days: option }) }}</a
            >
          </nav>
        </div>

        <p class="mt-1 text-xs text-gray-500">
          {{
            fill(t.window, {
              from: window.from,
              to: window.to,
              retention: window.retention_days,
            })
          }}
        </p>

        <dl class="mt-4 grid grid-cols-2 gap-4 text-sm">
          <div class="rounded border p-3">
            <dt class="text-gray-600">{{ t.views }}</dt>
            <dd class="text-2xl font-semibold" data-testid="total-views">{{ totals.views }}</dd>
          </div>
          <div class="rounded border p-3">
            <dt class="text-gray-600">{{ t.busiest_day }}</dt>
            <dd class="text-2xl font-semibold" data-testid="busiest-day">
              {{ totals.busiestDay ? totals.busiestDay.visitors : 0 }}
              <span v-if="totals.busiestDay" class="text-sm font-normal text-gray-500">
                {{ fill(t.on_day, { day: totals.busiestDay.day }) }}
              </span>
            </dd>
          </div>
        </dl>

        <!--
          A bar per day. 🛑 Not a summed "unique visitors" figure: see the
          computed property for why that number cannot be added up.
        -->
        <template v-if="traffic.length">
          <!-- A picture of the table under it, so it is hidden from a screen
               reader and nothing is only in it. -->
          <div aria-hidden="true" class="mt-4 flex h-24 items-end gap-1" data-testid="traffic-bars">
            <div
              v-for="row in traffic"
              :key="row.day"
              class="flex-1 bg-gray-500"
              :style="{ height: `${Math.max(2, (row.views / peak) * 100)}%` }"
            />
          </div>

          <details class="mt-3 text-sm" data-testid="traffic-days">
            <summary class="cursor-pointer text-gray-600">{{ t.daily }}</summary>
            <ScrollTable :label="t.daily">
              <table class="mt-3 w-full text-sm">
                <thead class="text-left text-gray-600">
                  <tr>
                    <th scope="col" class="py-1">{{ t.col_day }}</th>
                    <th scope="col" class="py-1 text-right">{{ t.col_views }}</th>
                    <th scope="col" class="py-1 text-right">{{ t.col_visitors }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="row in traffic" :key="row.day" class="border-t">
                    <td class="py-1">{{ row.day }}</td>
                    <td class="py-1 text-right">{{ row.views }}</td>
                    <td class="py-1 text-right">{{ row.visitors }}</td>
                  </tr>
                </tbody>
              </table>
            </ScrollTable>
          </details>
        </template>

        <p v-else class="mt-4 text-sm text-gray-500">{{ t.nothing_yet }}</p>
      </section>

      <!-- ───────────────────────────────── SPEC 8.17.8's per-domain figures -->
      <section v-if="domains.length" class="mt-10" data-testid="analytics-domains">
        <h2 class="text-lg font-medium">{{ t.by_domain }}</h2>
        <p class="mt-1 text-sm text-gray-600">
          {{ t.by_domain_intro }}
        </p>

        <ScrollTable :label="t.by_domain">
          <table class="mt-3 w-full text-sm">
            <thead class="text-left text-gray-600">
              <tr>
                <th scope="col" class="py-1">{{ t.col_host }}</th>
                <th scope="col" class="py-1 text-right">{{ t.col_views }}</th>
                <th scope="col" class="py-1 text-right">
                  {{ t.col_visitor_days }}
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
        </ScrollTable>
        <p class="mt-2 text-xs text-gray-600">{{ t.visitor_days_note }}</p>
      </section>

      <!-- ───────────────────────────────────────────────────── top pages -->
      <section v-if="pages.length" class="mt-10" data-testid="analytics-pages">
        <h2 class="text-lg font-medium">{{ t.pages }}</h2>

        <ScrollTable :label="t.pages">
          <table class="mt-3 w-full text-sm">
            <thead class="text-left text-gray-600">
              <tr>
                <th scope="col" class="py-1">{{ t.col_path }}</th>
                <th scope="col" class="py-1 text-right">{{ t.col_views }}</th>
                <th scope="col" class="py-1 text-right">
                  {{ t.col_visitor_days }}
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
        </ScrollTable>
        <p class="mt-2 text-xs text-gray-600">{{ t.visitor_days_note }}</p>
      </section>

      <!-- ─────────────────────────────── SPEC 8.17.5's k-anonymous queries -->
      <section class="mt-10" data-testid="analytics-queries">
        <h2 class="text-lg font-medium">{{ t.searches }}</h2>
        <p class="mt-1 text-sm text-gray-600">
          {{ t.searches_intro_before }} <strong>{{ k_anonymity }}</strong>
          {{ t.searches_intro_after }}
        </p>

        <p v-if="queries.length" class="mt-2 text-xs text-gray-600">{{ t.peak_note }}</p>
        <ScrollTable v-if="queries.length" :label="t.searches">
          <table class="mt-3 w-full text-sm">
            <thead class="text-left text-gray-600">
              <tr>
                <th scope="col" class="py-1">{{ t.col_query }}</th>
                <th scope="col" class="py-1 text-right">{{ t.col_searches }}</th>
                <th scope="col" class="py-1 text-right">
                  {{ t.col_peak }}
                </th>
                <th scope="col" class="py-1 text-right">{{ t.col_no_results }}</th>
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
        </ScrollTable>

        <p v-else class="mt-3 text-sm text-gray-500">
          {{ fill(t.no_queries, { k: k_anonymity }) }}
        </p>

        <p
          v-if="suppressed_queries > 0"
          class="mt-2 text-xs text-gray-500"
          data-testid="suppressed-queries"
        >
          {{
            fill(suppressed_queries === 1 ? t.suppressed_one : t.suppressed_many, {
              count: suppressed_queries,
              k: k_anonymity,
            })
          }}
        </p>
      </section>

      <!-- ───────────────────────── SPEC 8.17.7's "was this page helpful" -->
      <section v-if="feedback.length" class="mt-10" data-testid="analytics-feedback">
        <h2 class="text-lg font-medium">{{ t.feedback }}</h2>
        <p class="mt-1 text-sm text-gray-600">
          {{ t.feedback_intro }}
        </p>

        <ScrollTable :label="t.feedback">
          <table class="mt-3 w-full text-sm">
            <thead class="text-left text-gray-600">
              <tr>
                <th scope="col" class="py-1">{{ t.col_path }}</th>
                <th scope="col" class="py-1 text-right">{{ t.col_helpful }}</th>
                <th scope="col" class="py-1 text-right">{{ t.col_unhelpful }}</th>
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
        </ScrollTable>
      </section>
    </template>

    <!-- ──────────────── SPEC 8.17.7's broken links, on their own switch -->
    <section
      v-if="settings.broken_link_reports_enabled && broken_links.length"
      class="mt-10"
      data-testid="analytics-broken-links"
    >
      <h2 class="text-lg font-medium">{{ t.broken_links }}</h2>
      <p class="mt-1 text-sm text-gray-600">
        {{ t.broken_intro }}
      </p>

      <ScrollTable :label="t.broken_links">
        <table class="mt-3 w-full text-sm">
          <thead class="text-left text-gray-600">
            <tr>
              <th scope="col" class="py-1">{{ t.col_missing }}</th>
              <th scope="col" class="py-1">{{ t.col_linked_from }}</th>
              <th scope="col" class="py-1 text-right">{{ t.col_hits }}</th>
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
      </ScrollTable>
    </section>
  </main>
</template>
