<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The top bar's search, as a page (RM-325, §17 P48 D2b): the projects,
  versions and builds of this organisation that the person may open.

  - A page of results, not a pop-up list under the box. It is reached, read
    and left with the keyboard like any other page, a screen reader is told
    what it found by the headings, and its address can be kept or shared.
  - 🛑 The controller decides what is listed. Every result is something this
    person may open, so no link here leads to a 404.
  - A build is named by the last eight characters of its identifier, as on
    the builds list: the first twelve are the time it was made, which two
    builds started together share.
-->
<script setup>
import { Head, Link, router } from '@inertiajs/vue3'
import { Search } from '@lucide/vue'
import { computed, ref } from 'vue'
import BuildState from '@/Components/BuildState.vue'
import FormField from '@/Components/FormField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import { Button } from '@/Components/ui/button'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  query: { type: String, required: true },
  projects: { type: Array, required: true },
  versions: { type: Array, required: true },
  builds: { type: Array, required: true },
  more: { type: Boolean, default: false },
  // How many of each kind the server lists, for the sentence that says so.
  limit: { type: Number, required: true },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})

const typed = ref(props.query)
const found = computed(
  () => props.projects.length + props.versions.length + props.builds.length > 0,
)

function search() {
  router.get(`/o/${props.organisation.slug}/search`, { q: typed.value.trim() })
}

function when(iso) {
  return new Date(iso).toLocaleString()
}
</script>

<template>
  <Head :title="query ? `${t.title} — ${query}` : t.title" />

  <PageBody width="narrow">
    <PageHeader :title="t.title" :intro="fill(t.intro, { organisation: organisation.name })" />

    <form
      role="search"
      :aria-label="t.title"
      class="flex flex-col items-start gap-3"
      data-testid="search-form"
      @submit.prevent="search"
    >
      <FormField
        v-model="typed"
        name="q"
        type="search"
        :label="t.label"
        :help="t.help"
        class="w-full"
        autocomplete="off"
        spellcheck="false"
        maxlength="100"
      />
      <Button type="submit">
        <Search aria-hidden="true" />
        {{ t.submit }}
      </Button>
    </form>

    <template v-if="query">
      <h2 class="text-lg font-semibold break-words" data-testid="results-for">
        {{ fill(t.results_for, { query }) }}
      </h2>

      <p v-if="!found" class="text-muted-foreground" role="status" data-testid="search-none">
        {{ fill(t.none, { query }) }}
      </p>

      <PageNotice v-if="more" tone="info" data-testid="search-more">
        {{ fill(t.more, { count: limit }) }}
      </PageNotice>

      <PagePanel v-if="projects.length" :title="t.projects" :level="3" flush>
        <ul class="divide-y" data-search-group="projects">
          <li v-for="project in projects" :key="project.slug" class="px-5 py-3">
            <Link
              :href="project.href"
              class="text-primary inline-flex min-h-11 flex-wrap items-center gap-x-3 font-semibold break-words underline-offset-4 hover:underline"
            >
              {{ project.name }}
              <code class="text-muted-foreground font-mono text-sm font-normal">{{
                project.slug
              }}</code>
            </Link>
          </li>
        </ul>
      </PagePanel>

      <PagePanel v-if="versions.length" :title="t.versions" :level="3" flush>
        <Table :label="t.versions" class="min-w-[28rem]" data-search-group="versions">
          <thead>
            <tr>
              <th scope="col">{{ t.col_version }}</th>
              <th scope="col">{{ t.col_project }}</th>
              <th scope="col">{{ t.col_language }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="version in versions" :key="`${version.href}:${version.slug}`">
              <th scope="row">
                <Link
                  :href="version.href"
                  class="text-primary inline-flex min-h-11 items-center font-mono font-semibold break-all underline-offset-4 hover:underline"
                  >{{ version.slug }}</Link
                >
              </th>
              <td class="break-words">{{ version.project }}</td>
              <td>
                <code class="font-mono">{{ version.language }}</code>
              </td>
            </tr>
          </tbody>
        </Table>
      </PagePanel>

      <PagePanel v-if="builds.length" :title="t.builds" :level="3" flush>
        <Table :label="t.builds" class="min-w-[36rem]" data-search-group="builds">
          <thead>
            <tr>
              <th scope="col">{{ t.col_build }}</th>
              <th scope="col">{{ t.col_project }}</th>
              <th scope="col">{{ t.col_state }}</th>
              <th scope="col">{{ t.col_finished }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="build in builds" :key="build.id">
              <th scope="row">
                <Link
                  :href="build.href"
                  :aria-label="fill(t.build_named, { id: build.id.slice(-8) })"
                  class="text-primary inline-flex min-h-11 items-center font-mono font-semibold underline-offset-4 hover:underline"
                  >{{ build.id.slice(-8) }}</Link
                >
              </th>
              <td class="break-words">
                {{ build.project }}
                <code class="text-muted-foreground font-mono text-sm">{{ build.version }}</code>
              </td>
              <td><BuildState :state="build.state" :labels="t.states" /></td>
              <td>
                <time v-if="build.finished_at" :datetime="build.finished_at">{{
                  when(build.finished_at)
                }}</time>
                <span v-else class="text-muted-foreground">{{ t.not_yet }}</span>
              </td>
            </tr>
          </tbody>
        </Table>
      </PagePanel>
    </template>
  </PageBody>
</template>
