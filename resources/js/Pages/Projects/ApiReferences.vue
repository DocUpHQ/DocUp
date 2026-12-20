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
import { Button } from '@/Components/ui/button'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

// 🛑 SPEC 8.23.4: the renderer is server-side state, set per project with a
// per-reference override keyed by component and reference name. Every rule is
// the server's (App\Projects\ApiReferenceSettings, the same service API v3
// calls), so this page only collects the choice.
const props = defineProps({
  project: { type: Object, required: true },
  nav: { type: Object, required: true },
  renderers: { type: Array, required: true },
  default_renderer: { type: String, required: true },
  references: { type: Array, default: () => [] },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})

const projectRenderer = ref(props.default_renderer)
const overrides = reactive(
  Object.fromEntries(
    props.references.map((reference) => [key(reference), reference.renderer ?? '']),
  ),
)
const saved = ref(false)

function key(reference) {
  return reference.component + '/' + reference.name
}

function label(renderer) {
  return props.t['renderer_' + renderer] ?? renderer
}

// The page's own path, as every settings page does: a page never rebuilds its
// tenant's URL in JavaScript.
function saveDefault() {
  router.put(
    window.location.pathname,
    { renderer: projectRenderer.value },
    { preserveScroll: true, onSuccess: () => (saved.value = true) },
  )
}

function saveReference(reference) {
  router.put(
    window.location.pathname + '/' + reference.component + '/' + reference.name,
    { renderer: overrides[key(reference)] === '' ? null : overrides[key(reference)] },
    { preserveScroll: true, onSuccess: () => (saved.value = true) },
  )
}
</script>

<template>
  <Head :title="`${t.title} — ${project.name}`" />

  <ProjectFrame :nav="nav" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro" />

    <PageNotice v-if="saved" tone="success" role="status" data-testid="api-references-saved">
      {{ t.saved }}
    </PageNotice>

    <PagePanel :title="t.default_heading">
      <form class="flex flex-wrap items-end gap-3" @submit.prevent="saveDefault">
        <div class="flex flex-col gap-1.5">
          <label for="api-references-default" class="text-sm font-medium">{{
            t.default_label
          }}</label>
          <NativeSelect
            id="api-references-default"
            v-model="projectRenderer"
            data-testid="default-renderer"
          >
            <option v-for="renderer in renderers" :key="renderer" :value="renderer">
              {{ label(renderer) }}
            </option>
          </NativeSelect>
        </div>
        <Button type="submit">{{ t.save }}</Button>
      </form>
    </PagePanel>

    <PagePanel :title="t.references_heading" flush>
      <p v-if="references.length === 0" class="text-muted-foreground p-5">
        {{ t.references_empty }}
      </p>
      <Table v-else :label="t.references_heading" class="min-w-[44rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[30%]">{{ t.column_reference }}</th>
            <th scope="col" class="w-[18%]">{{ t.column_component }}</th>
            <th scope="col" class="w-[18%]">{{ t.column_versions }}</th>
            <th scope="col" class="w-[34%]">{{ t.column_viewer }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="reference in references"
            :key="key(reference)"
            :data-reference-row="reference.name"
          >
            <th scope="row">
              <span class="font-semibold">{{ reference.title }}</span>
              <code class="text-muted-foreground block font-mono text-xs">{{
                reference.name
              }}</code>
            </th>
            <td>
              <code class="font-mono">{{ reference.component_key }}</code>
            </td>
            <td>{{ reference.versions.join(', ') }}</td>
            <td>
              <form class="flex items-center gap-2" @submit.prevent="saveReference(reference)">
                <NativeSelect
                  v-model="overrides[key(reference)]"
                  :aria-label="`${t.column_viewer}: ${reference.title}`"
                  data-testid="reference-renderer"
                >
                  <option value="">
                    {{ fill(t.inherit, { renderer: label(default_renderer) }) }}
                  </option>
                  <option v-for="renderer in renderers" :key="renderer" :value="renderer">
                    {{ label(renderer) }}
                  </option>
                </NativeSelect>
                <Button type="submit" variant="outline" size="sm">{{ t.save }}</Button>
              </form>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>
  </PageBody>
</template>
