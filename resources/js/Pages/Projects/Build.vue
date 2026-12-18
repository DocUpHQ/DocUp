<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  One build: what it was, why it failed if it did, and its log (§8.5.21,
  §8.5.24, §17 P48 D2; RM-319).

  - 🛑 **The log is text, and is rendered as text.** A build writes whatever
    its tools write, so a line is never parsed as markup.
  - 🛑 **The log's box scrolls, so it takes focus** (WCAG 2.1.1): a keyboard
    scrolls what it can reach, and a region nobody can tab to is one a
    keyboard cannot read to the end of.
  - 🛑 **A log still being written says so.** A build that is running has
    more to come, and half a log shown as the whole reads as a build that
    stopped.

  Reading only: nothing on this page changes anything.
-->
<script setup>
import { Head, Link, router } from '@inertiajs/vue3'
import { ChevronLeft, RefreshCw } from '@lucide/vue'
import { computed } from 'vue'
import BuildState from '@/Components/BuildState.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import { Button } from '@/Components/ui/button'
import { fill } from '@/messages.js'

const props = defineProps({
  nav: { type: Object, required: true },
  project: { type: Object, required: true },
  build: { type: Object, required: true },
  log: { type: Object, required: true },
  builds_href: { type: String, required: true },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

/*
 * A build's identifier is 32 characters, and it begins with the time it was
 * made. The last eight are what tells two apart, as on the list.
 */
const shortId = computed(() => props.build.id.slice(-8))
const title = computed(() => fill(props.t.build_title, { id: shortId.value }))

function when(iso) {
  return new Date(iso).toLocaleString()
}

function count(number) {
  return new Intl.NumberFormat().format(number)
}

/* The same page again, for the lines written since it was read. */
function readAgain() {
  router.reload({ only: ['build', 'log'], preserveScroll: true })
}
</script>

<template>
  <Head :title="`${title} — ${project.name}`" />

  <ProjectFrame :nav="nav" />

  <PageBody>
    <PageHeader :title="title">
      <template #below>
        <p class="mt-1.5 font-mono text-[0.8125rem] break-all" data-build-id>{{ build.id }}</p>
      </template>
      <Button as-child variant="outline">
        <Link :href="builds_href">
          <ChevronLeft aria-hidden="true" />
          {{ t.back }}
        </Link>
      </Button>
    </PageHeader>

    <PageNotice v-if="build.cancel_requested_at" tone="warning" role="note">
      {{ t.cancel_requested }}
    </PageNotice>

    <PageNotice
      v-if="build.failure"
      tone="danger"
      role="note"
      :title="t.failure"
      data-testid="build-failure"
    >
      <p>{{ build.failure.message }}</p>
      <p class="mt-1">
        <code class="font-mono text-[0.8125rem]">{{ build.failure.identifier }}</code>
      </p>
    </PageNotice>

    <PagePanel :title="t.facts">
      <dl class="grid gap-x-6 gap-y-4 sm:grid-cols-2 lg:grid-cols-4" data-testid="build-facts">
        <div>
          <dt class="text-muted-foreground text-sm">{{ t.version }}</dt>
          <dd class="mt-1">
            <code class="font-mono font-semibold break-all">{{ build.version }}</code>
          </dd>
        </div>
        <div>
          <dt class="text-muted-foreground text-sm">{{ t.state }}</dt>
          <dd class="mt-1"><BuildState :state="build.state" :labels="t.states" /></dd>
        </div>
        <div>
          <dt class="text-muted-foreground text-sm">{{ t.kind }}</dt>
          <dd class="mt-1 font-medium">{{ t.kind_names?.[build.kind] ?? build.kind }}</dd>
        </div>
        <div v-if="build.commit">
          <dt class="text-muted-foreground text-sm">{{ t.commit }}</dt>
          <dd class="mt-1">
            <code class="font-mono break-all">{{ build.commit }}</code>
          </dd>
        </div>
        <!-- An uploaded build was never in the queue, and says nothing about one. -->
        <div v-if="build.queued_at">
          <dt class="text-muted-foreground text-sm">{{ t.queued }}</dt>
          <dd class="mt-1 font-medium">
            <time :datetime="build.queued_at">{{ when(build.queued_at) }}</time>
          </dd>
        </div>
        <div>
          <dt class="text-muted-foreground text-sm">{{ t.started }}</dt>
          <dd class="mt-1 font-medium">
            <time v-if="build.started_at" :datetime="build.started_at">{{
              when(build.started_at)
            }}</time>
            <template v-else>{{ t.not_yet }}</template>
          </dd>
        </div>
        <div>
          <dt class="text-muted-foreground text-sm">{{ t.finished }}</dt>
          <dd class="mt-1 font-medium">
            <time v-if="build.finished_at" :datetime="build.finished_at">{{
              when(build.finished_at)
            }}</time>
            <template v-else>{{ t.not_yet }}</template>
          </dd>
        </div>
        <div v-if="build.exit_code !== null">
          <dt class="text-muted-foreground text-sm">{{ t.exit_code }}</dt>
          <dd class="mt-1 font-mono font-medium">{{ build.exit_code }}</dd>
        </div>
        <div v-if="build.files > 0">
          <dt class="text-muted-foreground text-sm">{{ t.files }}</dt>
          <dd class="mt-1 font-medium">{{ count(build.files) }}</dd>
        </div>
        <div v-if="build.bytes > 0">
          <dt class="text-muted-foreground text-sm">{{ t.size }}</dt>
          <dd class="mt-1 font-medium">{{ fill(t.bytes, { count: count(build.bytes) }) }}</dd>
        </div>
      </dl>
    </PagePanel>

    <PagePanel :title="t.log" flush data-testid="build-log">
      <template #action>
        <Button type="button" variant="outline" size="sm" data-log-refresh @click="readAgain">
          <RefreshCw aria-hidden="true" />
          {{ t.refresh }}
        </Button>
      </template>

      <div class="flex flex-col gap-3 p-5">
        <PageNotice v-if="!log.complete" role="status" data-log-running>
          {{ t.log_running }}
        </PageNotice>
        <PageNotice v-if="log.capped" tone="warning" role="note">{{ t.log_capped }}</PageNotice>
        <p v-if="log.from > 1" class="text-muted-foreground text-sm">
          {{ fill(t.log_from, { line: log.from }) }}
        </p>
        <p v-if="log.omitted > 0" class="text-muted-foreground text-sm">
          {{ fill(t.log_omitted, { count: log.omitted }) }}
        </p>

        <p v-if="log.lines.length === 0" class="text-muted-foreground" data-log-empty>
          {{ t.log_empty }}
        </p>
        <pre
          v-else
          tabindex="0"
          role="region"
          :aria-label="t.log_label"
          class="bg-muted focus-visible:outline-ring max-h-[36rem] overflow-auto rounded-md border p-4 font-mono text-[0.8125rem] leading-relaxed focus-visible:outline-2 focus-visible:outline-offset-2"
          data-log-lines
        ><template v-for="line in log.lines" :key="line.seq">{{ line.text + '\n' }}</template></pre>

        <div v-if="log.next !== null || log.from > 1" class="flex flex-wrap gap-3">
          <Button v-if="log.from > 1" as-child variant="outline">
            <Link :href="build.href" data-log-first>{{ t.log_first }}</Link>
          </Button>
          <Button v-if="log.next !== null" as-child variant="outline">
            <Link :href="`${build.href}?from=${log.next}`" data-log-more>{{ t.log_more }}</Link>
          </Button>
        </div>
      </div>
    </PagePanel>
  </PageBody>
</template>
