<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { computed, reactive, ref } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import { Button } from '@/Components/ui/button'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { Textarea } from '@/Components/ui/textarea'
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
const origins = reactive(
  Object.fromEntries(
    props.references.map((reference) => [
      key(reference),
      (reference.try_it_out_origins ?? []).join('\n'),
    ]),
  ),
)
const saved = ref(false)
const page = usePage()

/*
 * Laravel names a refused origin by its position, `origins.2`, and only the
 * whole-list error was shown, so an over-long origin was dropped silently
 * (RM-704).
 */
const originsError = computed(() => {
  const errors = page.props.errors ?? {}
  const key = Object.keys(errors).find((name) => name === 'origins' || name.startsWith('origins.'))

  return key ? errors[key] : null
})

/*
 * "Saved" belongs to the last save alone: it goes when one starts and stays
 * away when one is refused. It stayed beside a later refusal, so nobody could
 * tell whether the allowlist had changed (RM-786, B40-15).
 */
const saving = {
  preserveScroll: true,
  onStart: () => (saved.value = false),
  onError: () => (saved.value = false),
  onSuccess: () => (saved.value = true),
}

function key(reference) {
  return reference.component + '/' + reference.name
}

/*
 * An id from the component and the name, since two components can each have
 * a reference called `api`: built from the name alone, a label named the
 * other row's field (RM-786, B40-14).
 */
function fieldId(reference) {
  return `try-it-out-${reference.component}-${reference.name}`.replace(/[^A-Za-z0-9_-]/g, '-')
}

function label(renderer) {
  return props.t['renderer_' + renderer] ?? renderer
}

// The page's own path, as every settings page does: a page never rebuilds its
// tenant's URL in JavaScript.
function saveDefault() {
  router.put(window.location.pathname, { renderer: projectRenderer.value }, saving)
}

// SPEC 8.23.7: the document's own servers are offered, never applied by themselves.
function suggest(reference, origin) {
  const lines = origins[key(reference)]
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line !== '')

  if (!lines.includes(origin)) {
    origins[key(reference)] = [...lines, origin].join('\n')
  }
}

function saveTryItOut(reference) {
  router.put(
    window.location.pathname + '/' + reference.component + '/' + reference.name + '/try-it-out',
    {
      origins: origins[key(reference)]
        .split('\n')
        .map((line) => line.trim())
        .filter((line) => line !== ''),
    },
    saving,
  )
}

function saveReference(reference) {
  router.put(
    window.location.pathname + '/' + reference.component + '/' + reference.name,
    { renderer: overrides[key(reference)] === '' ? null : overrides[key(reference)] },
    saving,
  )
}
</script>

<template>
  <Head :title="`${t.title} — ${project.name}`" />

  <ProjectFrame :nav="nav" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro" />

    <PageNotice v-if="originsError" tone="danger" role="alert" data-testid="api-references-error">
      {{ originsError }}
    </PageNotice>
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
              <form
                class="mt-3 flex flex-col gap-1.5"
                data-testid="try-it-out"
                @submit.prevent="saveTryItOut(reference)"
              >
                <label :for="fieldId(reference)" class="text-sm font-medium">
                  {{ t.try_it_out_label }}
                </label>
                <Textarea
                  :id="fieldId(reference)"
                  v-model="origins[key(reference)]"
                  rows="2"
                  class="font-mono text-xs"
                  spellcheck="false"
                  :aria-describedby="`${fieldId(reference)}-help`"
                />
                <p :id="`${fieldId(reference)}-help`" class="text-muted-foreground text-xs">
                  {{ t.try_it_out_help }}
                </p>
                <p
                  v-if="reference.servers.length > 0"
                  class="flex flex-wrap items-center gap-1.5 text-xs"
                >
                  <span class="text-muted-foreground">{{ t.suggestions }}</span>
                  <Button
                    v-for="server in reference.servers"
                    :key="server"
                    type="button"
                    variant="outline"
                    size="sm"
                    :aria-label="fill(t.suggestion_add, { origin: server })"
                    data-testid="suggestion"
                    @click="suggest(reference, server)"
                    ><code class="font-mono">{{ server }}</code></Button
                  >
                </p>
                <div>
                  <Button type="submit" variant="outline" size="sm">{{ t.try_it_out_save }}</Button>
                </div>
              </form>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>
  </PageBody>
</template>
