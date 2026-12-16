<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { computed, reactive, ref } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import CodedText from '../../Components/CodedText.vue'
import { fill, refusalLang } from '../../messages.js'
import ProjectNav from '../../Components/ProjectNav.vue'
import ScrollTable from '../../Components/ScrollTable.vue'

// 🛑 SPEC 8.14.6's draft, preview and publish, and SPEC 8.14.11's upload (RM-19,
// D1-01). Every rule is the server's: a draft is validated when it is
// saved, publication is refused below 3:1 unless overridden with a reason, and
// an upload is sniffed and re-encoded. This page only collects input and shows
// what the server answered, so it cannot disagree with API v3.
const props = defineProps({
  project: { type: Object, required: true },
  nav: { type: Object, required: true },
  revisions: { type: Array, default: () => [] },
  live_tokens: { type: Object, default: () => ({}) },
  token_names: { type: Array, default: () => [] },
  versions: { type: Array, default: () => [] },
  asset_kinds: { type: Array, default: () => [] },
  assets: { type: Array, default: () => [] },
  preview: { type: Object, default: null },
  status: { type: String, default: null },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

const page = usePage()
const errors = computed(() => page.props.errors ?? {})

const draft = reactive({
  tokens: JSON.stringify(props.live_tokens ?? {}, null, 2),
  version: props.preview?.version ?? props.versions[0]?.slug ?? '',
})

const publishing = reactive({ override_contrast: false, reason: '' })

const upload = reactive({ kind: props.asset_kinds[0] ?? 'logo', label: '' })
const file = ref(null)

// The page's own path, as the analytics screen explains: the organisation and
// project segments are already in the address bar, and rebuilding them here is
// how a page ends up writing to another tenant's project after a slug rename.
const base = () => window.location.pathname

function saveDraft() {
  router.post(base(), { ...draft }, { preserveScroll: true })
}

function previewOn(revisionId, version) {
  const query = new URLSearchParams({ preview: revisionId })

  if (version) {
    query.set('version', version)
  }

  router.get(`${base()}?${query.toString()}`, {}, { preserveScroll: true })
}

function publish(revisionId) {
  router.post(
    `${base()}/revisions/${revisionId}/publish`,
    { ...publishing },
    { preserveScroll: true },
  )
}

function sendUpload() {
  router.post(
    `${base()}/assets`,
    { ...upload, file: file.value?.files?.[0] ?? null },
    { forceFormData: true, preserveScroll: true },
  )
}

// The preview's resolved tokens as rows, so an operator reads exactly what a
// reader of that version would receive, light and dark side by side.
const previewRows = computed(() =>
  Object.entries(props.preview?.branding?.theme?.tokens ?? {}).map(([name, value]) => ({
    name,
    light: value?.light ?? '',
    dark: value?.dark ?? '',
  })),
)

const previewColour = (name) => props.preview?.branding?.theme?.tokens?.[name]?.light ?? null
</script>

<template>
  <Head :title="`${t.title} — ${project.name}`" />

  <ProjectNav :nav="nav" />

  <main class="mx-auto max-w-5xl p-8">
    <h1 class="text-2xl font-semibold">{{ t.title }}</h1>
    <p class="mt-2 text-sm text-gray-600">
      {{ t.intro_before }} <strong>{{ project.name }}</strong>. {{ t.intro_after }}
    </p>

    <p
      v-if="status"
      class="mt-4 rounded border border-green-300 bg-green-50 p-3 text-sm text-green-900"
      role="status"
      data-testid="theme-status"
    >
      {{ status }}
    </p>

    <!-- ───────────────────────────────────────────── SPEC 8.14.6's draft -->
    <section class="mt-8" data-testid="theme-draft">
      <h2 class="text-lg font-medium">{{ t.draft }}</h2>
      <form class="mt-4 space-y-3" @submit.prevent="saveDraft">
        <label class="block text-sm" for="theme-tokens">
          <strong>{{ t.tokens }}</strong>
          <span class="block text-gray-600">
            <CodedText :text="t.tokens_help" />
          </span>
        </label>
        <textarea
          id="theme-tokens"
          v-model="draft.tokens"
          rows="12"
          class="w-full rounded border border-gray-500 p-2 font-mono text-sm"
          :aria-invalid="errors.tokens ? 'true' : 'false'"
          :aria-describedby="errors.tokens ? 'theme-tokens-error' : undefined"
          spellcheck="false"
        ></textarea>
        <p
          v-if="errors.tokens"
          :lang="refusalLang(errors.tokens)"
          id="theme-tokens-error"
          role="alert"
          class="text-sm text-red-700"
          data-testid="theme-tokens-error"
        >
          {{ errors.tokens }}
        </p>

        <label class="block text-sm" for="theme-version">
          <strong>{{ t.preview_version }}</strong>
        </label>
        <select
          id="theme-version"
          v-model="draft.version"
          class="rounded border border-gray-500 p-1 text-sm"
        >
          <option
            v-for="version in versions"
            :key="`${version.language}/${version.slug}`"
            :value="version.slug"
          >
            {{ version.slug }} ({{ version.language }})
          </option>
        </select>

        <details class="text-sm text-gray-600">
          <summary>{{ t.token_names }}</summary>
          <p class="mt-2 font-mono text-xs">{{ token_names.join(', ') }}</p>
        </details>

        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1.5 text-sm font-medium text-white"
          data-testid="save-draft"
        >
          {{ t.save_draft }}
        </button>
      </form>
    </section>

    <!-- ─────────────────────────────────────────── SPEC 8.14.6's preview -->
    <section v-if="preview" class="mt-10" data-testid="theme-preview">
      <h2 class="text-lg font-medium">
        {{ t.preview_title
        }}<span v-if="preview.version">
          {{ fill(t.preview_on, { version: preview.version }) }}</span
        >
      </h2>
      <p class="mt-1 text-sm text-gray-600">
        {{ t.stylesheet }}
        <a :href="preview.branding.theme.stylesheet" class="underline">{{
          preview.branding.theme.stylesheet
        }}</a>
      </p>

      <div
        class="mt-4 flex items-center gap-3 rounded p-3 text-sm"
        :style="{
          background: previewColour('color.surface.page') ?? 'transparent',
          color: previewColour('color.text.primary') ?? 'inherit',
        }"
        data-testid="theme-swatch"
      >
        <span class="font-semibold">{{ previewColour('brand.name') ?? project.name }}</span>
        <span
          class="rounded px-2 py-1"
          :style="{
            background: previewColour('color.brand.primary') ?? 'transparent',
            color: previewColour('color.brand.on-primary') ?? 'inherit',
          }"
        >
          {{ t.primary }}
        </span>
      </div>

      <ScrollTable :label="t.resolved_tokens">
        <table class="mt-4 w-full text-left text-sm">
          <caption class="sr-only">
            {{
              t.resolved_tokens
            }}
          </caption>
          <thead>
            <tr>
              <th scope="col" class="py-1">{{ t.col_token }}</th>
              <th scope="col" class="py-1">{{ t.col_light }}</th>
              <th scope="col" class="py-1">{{ t.col_dark }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in previewRows" :key="row.name" class="border-t border-gray-200">
              <td class="py-1 font-mono">{{ row.name }}</td>
              <td class="py-1 font-mono">{{ row.light }}</td>
              <td class="py-1 font-mono">{{ row.dark }}</td>
            </tr>
          </tbody>
        </table>
      </ScrollTable>

      <form
        v-if="preview.state === 'draft'"
        class="mt-4 space-y-3"
        @submit.prevent="publish(preview.revision)"
      >
        <label class="flex items-start gap-3 text-sm">
          <input v-model="publishing.override_contrast" type="checkbox" class="mt-1" />
          <span>
            <strong>{{ t.override_contrast }}</strong>
            <span class="block text-gray-600">
              {{ t.override_help }}
            </span>
          </span>
        </label>
        <label v-if="publishing.override_contrast" class="block text-sm" for="theme-reason">
          <strong>{{ t.reason }}</strong>
        </label>
        <input
          v-if="publishing.override_contrast"
          id="theme-reason"
          v-model="publishing.reason"
          type="text"
          class="w-full rounded border border-gray-500 p-1 text-sm"
        />
        <p
          v-if="errors.publish"
          :lang="refusalLang(errors.publish)"
          role="alert"
          class="text-sm text-red-700"
          data-testid="theme-publish-error"
        >
          {{ errors.publish }}
        </p>
        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1.5 text-sm font-medium text-white"
          data-testid="publish-revision"
        >
          {{ t.publish }}
        </button>
      </form>
    </section>

    <!-- ────────────────────────────────────────────────────── revisions -->
    <section class="mt-10" data-testid="theme-revisions">
      <h2 class="text-lg font-medium">{{ t.revisions }}</h2>
      <p v-if="revisions.length === 0" class="mt-2 text-sm text-gray-600">
        {{ t.no_revisions }}
      </p>
      <ScrollTable v-else :label="t.revisions">
        <table class="mt-4 w-full text-left text-sm">
          <caption class="sr-only">
            {{
              t.revisions_caption
            }}
          </caption>
          <thead>
            <tr>
              <th scope="col" class="py-1">{{ t.col_revision }}</th>
              <th scope="col" class="py-1">{{ t.col_state }}</th>
              <th scope="col" class="py-1">{{ t.col_contrast }}</th>
              <th scope="col" class="py-1">
                <span class="sr-only">{{ t.col_actions }}</span>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="revision in revisions" :key="revision.id" class="border-t border-gray-200">
              <td class="py-1">{{ revision.revision_number }}</td>
              <td class="py-1">{{ revision.state }}</td>
              <td class="py-1">
                {{ revision.contrast_verdict
                }}<span v-if="revision.contrast_override"> {{ t.overridden }}</span>
              </td>
              <td class="py-1">
                <button
                  type="button"
                  class="underline"
                  @click="previewOn(revision.id, draft.version)"
                >
                  {{ t.preview }}
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </ScrollTable>
    </section>

    <!-- ───────────────────────────────────────────── SPEC 8.14.11's upload -->
    <section class="mt-10" data-testid="theme-assets">
      <h2 class="text-lg font-medium">{{ t.assets }}</h2>
      <p class="mt-2 text-sm text-gray-600">
        {{ t.assets_intro }}
      </p>
      <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="sendUpload">
        <label class="text-sm" for="asset-kind">
          <strong class="block">{{ t.kind }}</strong>
          <select id="asset-kind" v-model="upload.kind" class="rounded border border-gray-500 p-1">
            <option v-for="kind in asset_kinds" :key="kind" :value="kind">{{ kind }}</option>
          </select>
        </label>
        <label class="text-sm" for="asset-label">
          <strong class="block">{{ t.label }}</strong>
          <input
            id="asset-label"
            v-model="upload.label"
            type="text"
            class="rounded border border-gray-500 p-1"
          />
        </label>
        <label class="max-w-full text-sm" for="asset-file">
          <strong class="block">{{ t.file }}</strong>
          <input
            id="asset-file"
            ref="file"
            type="file"
            class="max-w-full rounded border border-gray-500 p-1"
          />
        </label>
        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1.5 text-sm font-medium text-white"
          data-testid="upload-asset"
        >
          {{ t.upload }}
        </button>
      </form>
      <p
        v-if="errors.file"
        :lang="refusalLang(errors.file)"
        role="alert"
        class="mt-2 text-sm text-red-700"
        data-testid="theme-file-error"
      >
        {{ errors.file }}
      </p>
      <ul class="mt-4 space-y-1 text-sm">
        <li v-for="asset in assets" :key="asset.id">
          <strong>{{ asset.label }}</strong> — {{ asset.kind }}, {{ asset.media_type }},
          <code>{{ asset.content_hash }}</code>
        </li>
      </ul>
    </section>
  </main>
</template>
