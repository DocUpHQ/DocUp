<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head } from '@inertiajs/vue3'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import StatusLine from '@/Components/StatusLine.vue'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

defineProps({
  project: { type: Object, required: true },
  nav: { type: Object, required: true },

  // 🛑 SPEC 8.24.9's flag: the live pages whose text lost a tag character, a
  // bidirectional control or a variation-selector run before search or an
  // agent read it. Decided by App\Knowledge\HiddenTextFlags; this page lists.
  hidden: { type: Object, required: true },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})
</script>

<template>
  <Head :title="`${t.title} — ${project.name}`" />

  <ProjectFrame :nav="nav" />

  <PageBody>
    <PageHeader :title="t.title" :intro="fill(t.intro, { name: project.name })" />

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
