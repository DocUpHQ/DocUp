<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { computed, reactive, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'

// 🛑 SPEC 8.14.6's draft, preview and publish, and SPEC 8.14.11's upload (Phase 43,
// RM-19 D1-01). Every rule is the server's: a draft is validated when it is
// saved, publication is refused below 3:1 unless overridden with a reason, and
// an upload is sniffed and re-encoded. This page only collects input and shows
// what the server answered, so it cannot disagree with API v3.
const props = defineProps({
  project: { type: Object, required: true },
  revisions: { type: Array, default: () => [] },
  live_tokens: { type: Object, default: () => ({}) },
  token_names: { type: Array, default: () => [] },
  versions: { type: Array, default: () => [] },
  asset_kinds: { type: Array, default: () => [] },
  assets: { type: Array, default: () => [] },
  preview: { type: Object, default: null },
  status: { type: String, default: null },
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
  <main class="mx-auto max-w-5xl p-8">
    <h1 class="text-2xl font-semibold">Theme</h1>
    <p class="mt-2 text-sm text-gray-600">
      Branding for <strong>{{ project.name }}</strong>. A draft changes nothing a reader sees until
      it is published, and the preview below is the exact branding a reader of the chosen version
      would receive.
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
      <h2 class="text-lg font-medium">Draft a revision</h2>
      <form class="mt-4 space-y-3" @submit.prevent="saveDraft">
        <label class="block text-sm" for="theme-tokens">
          <strong>Tokens</strong>
          <span class="block text-gray-600">
            A JSON object of token names and values. Colour tokens take a value or a
            <code>{"light": …, "dark": …}</code> pair.
          </span>
        </label>
        <textarea
          id="theme-tokens"
          v-model="draft.tokens"
          rows="12"
          class="w-full rounded border border-gray-300 p-2 font-mono text-sm"
          :aria-invalid="errors.tokens ? 'true' : 'false'"
          aria-describedby="theme-tokens-error"
          spellcheck="false"
        ></textarea>
        <p
          v-if="errors.tokens"
          id="theme-tokens-error"
          class="text-sm text-red-700"
          data-testid="theme-tokens-error"
        >
          {{ errors.tokens }}
        </p>

        <label class="block text-sm" for="theme-version">
          <strong>Preview on version</strong>
        </label>
        <select
          id="theme-version"
          v-model="draft.version"
          class="rounded border border-gray-300 p-1 text-sm"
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
          <summary>Token names</summary>
          <p class="mt-2 font-mono text-xs">{{ token_names.join(', ') }}</p>
        </details>

        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1.5 text-sm font-medium text-white"
          data-testid="save-draft"
        >
          Save draft and preview
        </button>
      </form>
    </section>

    <!-- ─────────────────────────────────────────── SPEC 8.14.6's preview -->
    <section v-if="preview" class="mt-10" data-testid="theme-preview">
      <h2 class="text-lg font-medium">
        Preview of this revision<span v-if="preview.version"> on {{ preview.version }}</span>
      </h2>
      <p class="mt-1 text-sm text-gray-600">
        Stylesheet:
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
          Primary
        </span>
      </div>

      <table class="mt-4 w-full text-left text-sm">
        <caption class="sr-only">
          Resolved tokens
        </caption>
        <thead>
          <tr>
            <th scope="col" class="py-1">Token</th>
            <th scope="col" class="py-1">Light</th>
            <th scope="col" class="py-1">Dark</th>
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

      <form
        v-if="preview.state === 'draft'"
        class="mt-4 space-y-3"
        @submit.prevent="publish(preview.revision)"
      >
        <label class="flex items-start gap-3 text-sm">
          <input v-model="publishing.override_contrast" type="checkbox" class="mt-1" />
          <span>
            <strong>Publish below 3:1 contrast.</strong>
            <span class="block text-gray-600">
              Publication is refused below 3:1. An override needs a reason and is audited for as
              long as the revision is live.
            </span>
          </span>
        </label>
        <label v-if="publishing.override_contrast" class="block text-sm" for="theme-reason">
          <strong>Reason</strong>
        </label>
        <input
          v-if="publishing.override_contrast"
          id="theme-reason"
          v-model="publishing.reason"
          type="text"
          class="w-full rounded border border-gray-300 p-1 text-sm"
        />
        <p v-if="errors.publish" class="text-sm text-red-700" data-testid="theme-publish-error">
          {{ errors.publish }}
        </p>
        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1.5 text-sm font-medium text-white"
          data-testid="publish-revision"
        >
          Publish this revision
        </button>
      </form>
    </section>

    <!-- ────────────────────────────────────────────────────── revisions -->
    <section class="mt-10" data-testid="theme-revisions">
      <h2 class="text-lg font-medium">Revisions</h2>
      <p v-if="revisions.length === 0" class="mt-2 text-sm text-gray-600">
        No revision yet. The project inherits its organisation's theme.
      </p>
      <table v-else class="mt-4 w-full text-left text-sm">
        <caption class="sr-only">
          Theme revisions, newest first
        </caption>
        <thead>
          <tr>
            <th scope="col" class="py-1">Revision</th>
            <th scope="col" class="py-1">State</th>
            <th scope="col" class="py-1">Contrast</th>
            <th scope="col" class="py-1"><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="revision in revisions" :key="revision.id" class="border-t border-gray-200">
            <td class="py-1">{{ revision.revision_number }}</td>
            <td class="py-1">{{ revision.state }}</td>
            <td class="py-1">
              {{ revision.contrast_verdict
              }}<span v-if="revision.contrast_override"> (overridden)</span>
            </td>
            <td class="py-1">
              <button
                type="button"
                class="underline"
                @click="previewOn(revision.id, draft.version)"
              >
                Preview
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <!-- ───────────────────────────────────────────── SPEC 8.14.11's upload -->
    <section class="mt-10" data-testid="theme-assets">
      <h2 class="text-lg font-medium">Assets</h2>
      <p class="mt-2 text-sm text-gray-600">
        Uploads are sniffed and re-encoded, SVG is sanitised, and the file's own name is discarded.
        The stored hash is the value an asset token takes.
      </p>
      <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="sendUpload">
        <label class="text-sm" for="asset-kind">
          <strong class="block">Kind</strong>
          <select id="asset-kind" v-model="upload.kind" class="rounded border border-gray-300 p-1">
            <option v-for="kind in asset_kinds" :key="kind" :value="kind">{{ kind }}</option>
          </select>
        </label>
        <label class="text-sm" for="asset-label">
          <strong class="block">Label</strong>
          <input
            id="asset-label"
            v-model="upload.label"
            type="text"
            class="rounded border border-gray-300 p-1"
          />
        </label>
        <label class="text-sm" for="asset-file">
          <strong class="block">File</strong>
          <input id="asset-file" ref="file" type="file" />
        </label>
        <button
          type="submit"
          class="rounded bg-gray-900 px-3 py-1.5 text-sm font-medium text-white"
          data-testid="upload-asset"
        >
          Upload
        </button>
      </form>
      <p v-if="errors.file" class="mt-2 text-sm text-red-700" data-testid="theme-file-error">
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
