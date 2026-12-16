<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head } from '@inertiajs/vue3'
import { computed } from 'vue'
import CodedText from '../../Components/CodedText.vue'
import { fill } from '../../messages.js'
import ProjectNav from '../../Components/ProjectNav.vue'
import ScrollTable from '../../Components/ScrollTable.vue'

const props = defineProps({
  project: { type: Object, required: true },
  nav: { type: Object, required: true },

  // 🛑 SPEC 8.16.2's limits, READ FROM THE RUNNING SERVER by
  // App\Search\EngineLimits — not restated here. `innodb_ft_min_token_size` is
  // a server variable, so a page printing the specification's 3 while the
  // server said 4 would be wrong about the one number the reader came to check.
  limits: { type: Object, required: true },

  // SPEC 8.16.12's published capability matrix, generated from the drivers.
  capabilities: { type: Array, default: () => [] },

  engine: { type: Object, required: true },

  // 🛑 SPEC 8.12.21's state. "Search is disabled while the index lags the
  // policy" persists until a reindex runs and looks like an empty corpus from
  // every other angle, so it is said in words here.
  generations: { type: Object, required: true },

  versions: { type: Array, default: () => [] },
  ranking: { type: Object, required: true },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

// 🛑 Nothing on this page computes a limit, a capability or a verdict. Every
// value is the server's answer rendered: the engine reports its own limits
// (SPEC 8.16.2), the driver reports its own capabilities (SPEC 8.16.12), and
// App\Search\SearchGenerations reports whether search is disabled. A page that
// derived "disabled" from two numbers would be a second opinion about a
// fail-closed security gate.
const indexState = computed(() => {
  if (props.generations.disabled_because_stale) return 'disabled'
  if (!props.generations.indexed) return 'never-indexed'
  return 'live'
})

const unsupported = computed(() => props.capabilities.filter((row) => !row.supported))
const supported = computed(() => props.capabilities.filter((row) => row.supported))
</script>

<template>
  <Head :title="`${t.title} — ${project.name}`" />

  <ProjectNav :nav="nav" />

  <main class="mx-auto max-w-3xl p-8">
    <h1 class="text-2xl font-semibold">{{ t.title }}</h1>
    <p class="mt-2 text-sm text-gray-600">
      {{ t.intro_before }} <strong>{{ project.name }}</strong>{{ t.intro_after }}
    </p>

    <!-- ──────────────────────────────────────────── SPEC 8.12.21's state -->
    <section class="mt-8" data-testid="search-state">
      <h2 class="text-lg font-medium">{{ t.state }}</h2>

      <p
        v-if="indexState === 'disabled'"
        class="mt-2 rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"
        data-testid="search-disabled"
      >
        <strong>{{ t.disabled_title }}</strong>
        {{
          fill(t.disabled_detail, {
            built: generations.built_under_policy_generation,
            current: generations.policy_generation,
          })
        }}
      </p>

      <p
        v-else-if="indexState === 'never-indexed'"
        class="mt-2 rounded border border-gray-300 bg-gray-50 p-3 text-sm text-gray-700"
        data-testid="search-never-indexed"
      >
        {{ t.never_indexed }}
      </p>

      <p v-else class="mt-2 text-sm text-gray-700" data-testid="search-live">
        {{ t.indexed }}
        <time v-if="generations.indexed_at" :datetime="generations.indexed_at">
          {{ generations.indexed_at }}
        </time>
        <span v-else>{{ t.unrecorded_time }}</span>
        {{
          fill(t.indexed_detail, {
            sections: generations.section_count.toLocaleString(),
            generation: generations.search_generation,
          })
        }}
      </p>
    </section>

    <!-- ───────────────────────────────── SPEC 8.16.2, the whole point -->
    <section class="mt-8" data-testid="search-limits">
      <h2 class="text-lg font-medium">{{ t.limits_title }}</h2>
      <p class="mt-2 text-sm text-gray-600">
        <strong>{{ limits.driver_label }}</strong>{{ t.limits_intro }}
      </p>

      <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-2 text-sm">
        <dt class="text-gray-500">{{ t.shortest_word }}</dt>
        <dd data-testid="min-token-size">
          {{
            fill(limits.min_token_size === 1 ? t.characters_one : t.characters_many, {
              count: limits.min_token_size,
            })
          }}
        </dd>

        <dt class="text-gray-500">{{ t.stopwords }}</dt>
        <dd data-testid="stopword-count">
          {{ limits.stopword_count }}
          <span v-if="limits.stopword_table" class="text-gray-500">
            {{ fill(t.stopwords_from, { table: limits.stopword_table }) }}
          </span>
        </dd>

        <dt class="text-gray-500">{{ t.stemming }}</dt>
        <dd>{{ limits.stemming ? t.yes : t.no }}</dd>

        <dt class="text-gray-500">{{ t.typo }}</dt>
        <dd>{{ limits.typo_tolerance ? t.yes : t.no }}</dd>
      </dl>

      <!-- 🛑 SPEC 8.16.2: "The illustration must use a TWO-character term."
           `go` is first because three characters clears the default minimum, so
           every example a well-meaning author reaches for (api, ssl, jwt) works
           and the surprise is never met until a reader reports it. ADR 0004
           calls "Why can't I find go?" the real first support question. -->
      <ScrollTable :label="t.examples_caption">
        <table class="mt-6 w-full text-left text-sm" data-testid="search-illustrations">
          <caption class="sr-only">
            {{
              t.examples_caption
            }}
          </caption>
          <thead>
            <tr class="border-b text-gray-500">
              <th scope="col" class="py-1 pr-4 font-medium">{{ t.col_searching }}</th>
              <th scope="col" class="py-1 pr-4 font-medium">{{ t.col_returns }}</th>
              <th scope="col" class="py-1 font-medium">{{ t.col_why }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="row in limits.illustrations"
              :key="row.term"
              class="border-b border-gray-100 align-top"
            >
              <th scope="row" class="py-2 pr-4 font-mono font-normal">{{ row.term }}</th>
              <td class="py-2 pr-4">{{ row.outcome }}</td>
              <td class="py-2 text-gray-600">
                {{ row.why }}
                <!-- 🛑 A measurement is labelled as one. ADR 0004's figure was
                   measured at 200,000 sections and no page render can repeat
                   it; presenting it as a live reading would over-claim a
                   precision this page does not have. -->
                <span v-if="!row.live" class="text-gray-500">{{ t.measured }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </ScrollTable>
    </section>

    <!-- ──────────────────────────── SPEC 8.16.12's capability matrix -->
    <section class="mt-8" data-testid="search-capabilities">
      <h2 class="text-lg font-medium">{{ t.syntax_title }}</h2>
      <p class="mt-2 text-sm text-gray-600">
        <CodedText :text="t.syntax_intro" />
      </p>

      <ul class="mt-4 space-y-1 text-sm">
        <li v-for="row in supported" :key="row.capability" class="text-gray-700">
          <span aria-hidden="true">✓</span>
          <span class="sr-only">{{ t.supported }}</span>
          {{ row.label }}
        </li>
      </ul>

      <ul class="mt-4 space-y-2 text-sm" data-testid="search-unsupported">
        <li v-for="row in unsupported" :key="row.capability" class="text-gray-600">
          <span aria-hidden="true">✗</span>
          <span class="sr-only">{{ t.not_supported }}</span>
          <strong class="font-medium">{{ row.label }}</strong>
          <span v-if="row.note"> — {{ row.note }}</span>
        </li>
      </ul>
    </section>

    <!-- ─────────────────────────────────── SPEC 8.16.9's three channels -->
    <section class="mt-8" data-testid="search-versions">
      <h2 class="text-lg font-medium">{{ t.indexed_title }}</h2>
      <p class="mt-2 text-sm text-gray-600">
        <CodedText :text="t.indexed_intro" />
      </p>

      <ScrollTable :label="t.indexed_title">
        <table class="mt-4 w-full text-left text-sm">
          <thead>
            <tr class="border-b text-gray-500">
              <th scope="col" class="py-1 pr-4 font-medium">{{ t.col_channel }}</th>
              <th scope="col" class="py-1 pr-4 font-medium">{{ t.col_version }}</th>
              <th scope="col" class="py-1 pr-4 font-medium">{{ t.col_extracted }}</th>
              <th scope="col" class="py-1 pr-4 font-medium">{{ t.col_sections }}</th>
              <th scope="col" class="py-1 font-medium">{{ t.col_skipped }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in versions" :key="row.channel" class="border-b border-gray-100">
              <th scope="row" class="py-2 pr-4 font-mono font-normal">{{ row.channel }}</th>
              <td class="py-2 pr-4">
                {{ row.slug ?? '—' }}
                <span v-if="row.slug && !row.indexed" class="text-amber-700">
                  {{ t.not_indexed }}
                </span>
              </td>
              <td class="py-2 pr-4">{{ row.report?.extracted_from ?? '—' }}</td>
              <td class="py-2 pr-4">{{ row.report?.sections ?? '—' }}</td>
              <!-- A skipped page is a page that is not findable, so it is a
                 number an operator needs rather than a detail. -->
              <td class="py-2">{{ row.report?.skipped ?? '—' }}</td>
            </tr>
          </tbody>
        </table>
      </ScrollTable>
    </section>

    <!-- ────────────────────────────────────── SPEC 8.16.3's ranking -->
    <section class="mt-8" data-testid="search-ranking">
      <h2 class="text-lg font-medium">{{ t.ranking_title }}</h2>
      <p class="mt-2 text-sm text-gray-600">
        <CodedText :text="t.ranking_intro" />
        <span v-if="!ranking.declared">
          <CodedText :text="t.ranking_defaults" />
        </span>
      </p>

      <ul v-if="ranking.ranking.length" class="mt-3 space-y-1 font-mono text-sm">
        <li v-for="row in ranking.ranking" :key="row.pattern">
          {{ row.pattern }} → {{ row.rank > 0 ? '+' : '' }}{{ row.rank }}
        </li>
      </ul>
      <p v-else class="mt-3 text-sm text-gray-500">{{ t.no_ranking }}</p>

      <p class="mt-4 text-sm text-gray-500">{{ t.never_indexed_patterns }}</p>
      <ul class="mt-1 space-y-1 font-mono text-sm">
        <li v-for="pattern in ranking.ignore" :key="pattern">{{ pattern }}</li>
      </ul>
    </section>

    <!-- ───────────────────────────────── SPEC 8.16.1's threshold -->
    <section class="mt-8" data-testid="search-engine">
      <h2 class="text-lg font-medium">{{ t.engine_title }}</h2>

      <p class="mt-2 text-sm text-gray-700">
        {{ engine.label }} —
        <span v-if="engine.needs_a_service">{{ t.needs_service }}</span>
        <span v-else>{{ t.no_service }}</span>.
        <span v-if="!engine.reachable" class="text-red-700" data-testid="engine-unreachable">
          {{ t.unreachable }}
        </span>
      </p>

      <p
        v-if="engine.above_threshold"
        class="mt-3 rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"
        data-testid="engine-threshold"
      >
        {{
          fill(t.threshold, {
            sections: engine.sections.toLocaleString(),
            threshold: engine.threshold.toLocaleString(),
          })
        }}
      </p>
    </section>
  </main>
</template>
