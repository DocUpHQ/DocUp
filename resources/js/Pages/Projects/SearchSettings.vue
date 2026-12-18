<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head } from '@inertiajs/vue3'
import { computed } from 'vue'
import { Check, X } from '@lucide/vue'
import CodedText from '@/Components/CodedText.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import StatusLine from '@/Components/StatusLine.vue'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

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

  <ProjectFrame :nav="nav" />

  <PageBody>
    <PageHeader :title="t.title" :intro="`${t.intro_before} ${project.name}${t.intro_after}`" />

    <div class="grid items-start gap-6 lg:grid-cols-2">
      <!-- ──────────────────────────────────────────── SPEC 8.12.21's state -->
      <PagePanel :title="t.state" data-testid="search-state">
        <PageNotice
          v-if="indexState === 'disabled'"
          tone="warning"
          role="note"
          :title="t.disabled_title"
          data-testid="search-disabled"
        >
          {{
            fill(t.disabled_detail, {
              built: generations.built_under_policy_generation,
              current: generations.policy_generation,
            })
          }}
        </PageNotice>

        <StatusLine
          v-else-if="indexState === 'never-indexed'"
          tone="neutral"
          class="text-sm"
          data-testid="search-never-indexed"
        >
          {{ t.never_indexed }}
        </StatusLine>

        <StatusLine v-else tone="success" class="text-sm" data-testid="search-live">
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
        </StatusLine>
      </PagePanel>

      <!-- ───────────────────────────────── SPEC 8.16.1's threshold -->
      <PagePanel :title="t.engine_title" data-testid="search-engine">
        <p class="text-sm">
          {{ engine.label }} —
          <span v-if="engine.needs_a_service">{{ t.needs_service }}</span>
          <span v-else>{{ t.no_service }}</span>.
          <span
            v-if="!engine.reachable"
            class="text-destructive font-semibold"
            data-testid="engine-unreachable"
          >
            {{ t.unreachable }}
          </span>
        </p>

        <PageNotice
          v-if="engine.above_threshold"
          tone="warning"
          role="note"
          class="mt-4"
          data-testid="engine-threshold"
        >
          {{
            fill(t.threshold, {
              sections: engine.sections.toLocaleString(),
              threshold: engine.threshold.toLocaleString(),
            })
          }}
        </PageNotice>
      </PagePanel>
    </div>

    <!-- ───────────────────────────────── SPEC 8.16.2, the whole point -->
    <PagePanel :title="t.limits_title" flush data-testid="search-limits">
      <template #intro>
        <strong class="text-foreground">{{ limits.driver_label }}</strong>{{ t.limits_intro }}
      </template>

      <dl
        class="grid grid-cols-[minmax(10rem,auto)_1fr] gap-x-6 gap-y-2.5 p-5 text-sm [&_dt]:text-muted-foreground"
      >
        <dt>{{ t.shortest_word }}</dt>
        <dd data-testid="min-token-size">
          {{
            fill(limits.min_token_size === 1 ? t.characters_one : t.characters_many, {
              count: limits.min_token_size,
            })
          }}
        </dd>

        <dt>{{ t.stopwords }}</dt>
        <dd data-testid="stopword-count">
          {{ limits.stopword_count }}
          <span v-if="limits.stopword_table" class="text-muted-foreground">
            {{ fill(t.stopwords_from, { table: limits.stopword_table }) }}
          </span>
        </dd>

        <dt>{{ t.stemming }}</dt>
        <dd>{{ limits.stemming ? t.yes : t.no }}</dd>

        <dt>{{ t.typo }}</dt>
        <dd>{{ limits.typo_tolerance ? t.yes : t.no }}</dd>
      </dl>

      <!-- 🛑 SPEC 8.16.2: "The illustration must use a TWO-character term."
           `go` is first because three characters clears the default minimum, so
           every example a well-meaning author reaches for (api, ssl, jwt) works
           and the surprise is never met until a reader reports it. ADR 0004
           calls "Why can't I find go?" the real first support question. -->
      <div class="border-t">
        <Table :label="t.examples_caption" class="min-w-[36rem]" data-testid="search-illustrations">
          <caption class="sr-only">
            {{
              t.examples_caption
            }}
          </caption>
          <thead>
            <tr>
              <th scope="col">{{ t.col_searching }}</th>
              <th scope="col">{{ t.col_returns }}</th>
              <th scope="col">{{ t.col_why }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in limits.illustrations" :key="row.term">
              <th scope="row" class="font-mono">{{ row.term }}</th>
              <td>{{ row.outcome }}</td>
              <td class="text-muted-foreground">
                {{ row.why }}
                <!-- 🛑 A measurement is labelled as one. ADR 0004's figure was
                   measured at 200,000 sections and no page render can repeat
                   it; presenting it as a live reading would over-claim a
                   precision this page does not have. -->
                <span v-if="!row.live">{{ t.measured }}</span>
              </td>
            </tr>
          </tbody>
        </Table>
      </div>
    </PagePanel>

    <div class="grid items-start gap-6 lg:grid-cols-2">
      <!-- ──────────────────────────── SPEC 8.16.12's capability matrix -->
      <PagePanel :title="t.syntax_title" data-testid="search-capabilities">
        <template #intro><CodedText :text="t.syntax_intro" /></template>

        <ul class="flex flex-col gap-2 text-sm">
          <li v-for="row in supported" :key="row.capability" class="flex items-start gap-2">
            <Check class="text-success mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span>
              <span class="sr-only">{{ t.supported }}</span>
              {{ row.label }}
            </span>
          </li>
        </ul>

        <ul class="mt-4 flex flex-col gap-2 border-t pt-4 text-sm" data-testid="search-unsupported">
          <li v-for="row in unsupported" :key="row.capability" class="flex items-start gap-2">
            <X class="text-muted-foreground mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span>
              <span class="sr-only">{{ t.not_supported }}</span>
              <strong class="font-semibold">{{ row.label }}</strong>
              <span v-if="row.note" class="text-muted-foreground [&_code]:font-mono">
                — <CodedText :text="row.note"
              /></span>
            </span>
          </li>
        </ul>
      </PagePanel>

      <!-- ────────────────────────────────────── SPEC 8.16.3's ranking -->
      <PagePanel :title="t.ranking_title" data-testid="search-ranking">
        <template #intro>
          <CodedText :text="t.ranking_intro" />
          <!-- The space is written out: one between two tags is dropped. -->
          <span v-if="!ranking.declared">{{ ' ' }}<CodedText :text="t.ranking_defaults" /></span>
        </template>

        <ul v-if="ranking.ranking.length" class="flex flex-col gap-1 font-mono text-sm">
          <li v-for="row in ranking.ranking" :key="row.pattern" class="break-all">
            {{ row.pattern }} → {{ row.rank > 0 ? '+' : '' }}{{ row.rank }}
          </li>
        </ul>
        <p v-else class="text-muted-foreground text-sm">{{ t.no_ranking }}</p>

        <p class="text-muted-foreground mt-4 border-t pt-4 text-sm">
          {{ t.never_indexed_patterns }}
        </p>
        <ul class="mt-2 flex flex-col gap-1 font-mono text-sm">
          <li v-for="pattern in ranking.ignore" :key="pattern" class="break-all">{{ pattern }}</li>
        </ul>
      </PagePanel>
    </div>

    <!-- ─────────────────────────────────── SPEC 8.16.9's three channels -->
    <PagePanel :title="t.indexed_title" flush data-testid="search-versions">
      <template #intro><CodedText :text="t.indexed_intro" /></template>

      <Table :label="t.indexed_title" class="min-w-[40rem]">
        <thead>
          <tr>
            <th scope="col">{{ t.col_channel }}</th>
            <th scope="col">{{ t.col_version }}</th>
            <th scope="col">{{ t.col_extracted }}</th>
            <th scope="col">{{ t.col_sections }}</th>
            <th scope="col">{{ t.col_skipped }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in versions" :key="row.channel">
            <th scope="row" class="font-mono">{{ row.channel }}</th>
            <td>
              {{ row.slug ?? '—' }}
              <span v-if="row.slug && !row.indexed" class="text-warning font-semibold">
                {{ t.not_indexed }}
              </span>
            </td>
            <td>{{ row.report?.extracted_from ?? '—' }}</td>
            <td>{{ row.report?.sections ?? '—' }}</td>
            <!-- A skipped page is a page that is not findable, so it is a
                 number an operator needs rather than a detail. -->
            <td>{{ row.report?.skipped ?? '—' }}</td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>
  </PageBody>
</template>
