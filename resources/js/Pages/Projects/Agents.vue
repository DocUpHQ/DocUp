<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { reactive, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import StatusLine from '@/Components/StatusLine.vue'
import { Button } from '@/Components/ui/button'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  project: { type: Object, required: true },
  nav: { type: Object, required: true },

  // SPEC 8.24.17's policy, as App\Projects\AiCrawlerSettings describes it:
  // each kind's choice, what it comes to, and the agents it names. The server
  // decides; this page only collects the three choices.
  crawlers: { type: Object, required: true },
  // SPEC 8.24.1: { agent_exposure, organisation_access, exposed }, from
  // App\Mcp\AgentAccessView. Exposure only narrows what the organisation allows.
  exposure: { type: Object, required: true },
  saved: { type: Boolean, default: false },

  // 🛑 SPEC 8.24.9's flag: the live pages whose text lost a tag character, a
  // bidirectional control or a variation-selector run before search or an
  // agent read it. Decided by App\Knowledge\HiddenTextFlags; this page lists.
  hidden: { type: Object, required: true },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

const exposureChoice = ref(props.exposure.agent_exposure)

function saveExposure() {
  router.put(
    window.location.pathname,
    { agent_exposure: exposureChoice.value },
    { preserveScroll: true },
  )
}

const choices = reactive(
  Object.fromEntries(props.crawlers.kinds.map((row) => [row.kind, row.choice])),
)

// The page's own path, as every settings page does.
function saveCrawlers() {
  router.put(window.location.pathname, { ...choices }, { preserveScroll: true })
}
</script>

<template>
  <Head>
    <title>{{ `${t.title} — ${project.name}` }}</title>
  </Head>

  <ProjectFrame :nav="nav" />

  <PageBody>
    <PageHeader :title="t.title" :intro="fill(t.intro, { name: project.name })" />

    <PageNotice v-if="saved" tone="success" data-testid="agents-saved">{{ t.saved }}</PageNotice>

    <PagePanel :title="t.exposure_title" data-testid="agent-exposure">
      <template #intro>{{ t.exposure_intro }}</template>

      <StatusLine
        :tone="exposure.exposed ? 'success' : 'neutral'"
        class="mb-4 text-sm"
        data-testid="agent-exposure-state"
      >
        {{ exposure.exposed ? t.exposed_yes : t.exposed_no }}
      </StatusLine>

      <form class="flex flex-wrap items-end gap-3" @submit.prevent="saveExposure">
        <div class="flex flex-col gap-1.5">
          <label for="agent-exposure" class="text-sm font-medium">{{ t.exposure_label }}</label>
          <NativeSelect
            id="agent-exposure"
            v-model="exposureChoice"
            data-testid="agent-exposure-choice"
          >
            <option value="inherit">{{ t.exposure_choices.inherit }}</option>
            <option value="exposed">{{ t.exposure_choices.exposed }}</option>
            <option value="hidden">{{ t.exposure_choices.hidden }}</option>
          </NativeSelect>
        </div>
        <Button type="submit" variant="outline" data-testid="agent-exposure-save">{{
          t.save
        }}</Button>
      </form>
    </PagePanel>

    <PagePanel :title="t.crawlers_title" data-testid="ai-crawlers">
      <template #intro>{{ t.crawlers_intro }}</template>

      <!-- 🛑 SPEC 8.24.17: "The dashboard MUST say that these are requests a
           crawler may ignore, and that only access control stops one." -->
      <PageNotice tone="info" role="note" class="mb-4" data-testid="ai-crawlers-honest">
        {{ t.crawlers_honest }}
      </PageNotice>

      <form class="flex flex-col gap-5" @submit.prevent="saveCrawlers">
        <div v-for="row in crawlers.kinds" :key="row.kind" class="flex flex-col gap-1.5">
          <label :for="`ai-crawlers-${row.kind}`" class="text-sm font-medium">
            {{ t.kinds[row.kind] }}
          </label>
          <NativeSelect
            :id="`ai-crawlers-${row.kind}`"
            v-model="choices[row.kind]"
            :aria-describedby="`ai-crawlers-${row.kind}-agents`"
            :data-testid="`ai-crawlers-${row.kind}`"
          >
            <option value="inherit">
              {{ fill(t.choice_inherit, { default: t.choices[row.installation] }) }}
            </option>
            <option value="allow">{{ t.choices.allow }}</option>
            <option value="refuse">{{ t.choices.refuse }}</option>
          </NativeSelect>
          <p :id="`ai-crawlers-${row.kind}-agents`" class="text-muted-foreground text-xs">
            {{ fill(t.agents_named, { agents: row.agents.join(', ') }) }}
          </p>
        </div>
        <p class="text-muted-foreground text-xs">
          {{ fill(t.list_reviewed, { date: crawlers.reviewed }) }}
        </p>
        <div>
          <Button type="submit" data-testid="ai-crawlers-save">{{ t.save }}</Button>
        </div>
      </form>
    </PagePanel>

    <PagePanel :title="t.hidden_title" flush data-testid="hidden-text">
      <template #intro>{{ t.hidden_intro }}</template>

      <StatusLine
        v-if="hidden.pages.length === 0"
        tone="success"
        class="px-5 pb-5 text-sm"
        data-testid="hidden-text-none"
      >
        {{ t.hidden_none }}
      </StatusLine>

      <template v-else>
        <Table :label="t.hidden_caption" class="min-w-[32rem]" data-testid="hidden-text-pages">
          <thead>
            <tr>
              <th scope="col">{{ t.col_version }}</th>
              <th scope="col">{{ t.col_page }}</th>
              <th scope="col" class="text-right">{{ t.col_flagged }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="page in hidden.pages" :key="`${page.version}/${page.path}`">
              <td>{{ page.version }}</td>
              <th scope="row" class="font-mono font-normal break-all">{{ page.path }}</th>
              <td class="text-right tabular-nums">{{ page.flagged.toLocaleString() }}</td>
            </tr>
          </tbody>
        </Table>
        <p
          v-if="hidden.total > hidden.pages.length"
          class="text-muted-foreground px-5 pb-5 text-sm"
          data-testid="hidden-text-more"
        >
          {{ fill(t.hidden_more, { shown: hidden.pages.length, total: hidden.total }) }}
        </p>
      </template>
    </PagePanel>
  </PageBody>
</template>
