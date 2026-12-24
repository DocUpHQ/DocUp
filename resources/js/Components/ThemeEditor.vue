<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { computed, reactive, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { Eye, Upload } from '@lucide/vue'
import CheckField from '@/Components/CheckField.vue'
import CodedText from '@/Components/CodedText.vue'
import ExternalLink from '@/Components/ExternalLink.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { Button } from '@/Components/ui/button'
import { Input } from '@/Components/ui/input'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { Textarea } from '@/Components/ui/textarea'
import { fill, refusalLang } from '@/messages.js'

// 🛑 SPEC 8.14.6's draft, preview and publish, and SPEC 8.14.11's upload (RM-19,
// D1-01). Every rule is the server's: a draft is validated when it is
// saved, publication is refused below 3:1 unless overridden with a reason, and
// an upload is sniffed and re-encoded. This page only collects input and shows
// what the server answered, so it cannot disagree with API v3.
//
// One editor for every rung an operator can write (RM-660): the project,
// organisation and installation theme pages each draw their own frame and
// title, and this, so a rule the page applies holds on all three.
const props = defineProps({
  // What is being branded, by name, for the page's words.
  subject: { type: String, required: true },
  // 'project', 'organisation' or 'installation': which words the page uses.
  scope: { type: String, default: 'project' },
  revisions: { type: Array, default: () => [] },
  revisions_total: { type: Number, default: 0 },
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
// The file chosen, kept when it is chosen: the field is the kit's, so the page
// holds no reference to the element behind it.
const file = ref(null)

function chooseFile(event) {
  file.value = event.target.files?.[0] ?? null
}

/*
 * How a revision's state and its contrast verdict look. The words are the
 * server's own identifiers, shown as they are stored.
 */
const STATE_TONES = { published: 'success', draft: 'info' }
const VERDICT_TONES = { pass: 'success', warn: 'warning', refuse: 'danger' }

// The page's own path, as the analytics screen explains: the organisation and
// project segments are already in the address bar, and rebuilding them here is
// how a page ends up writing to another tenant's project after a slug rename.
const base = () => window.location.pathname

/*
 * One request at a time. A double click on Save draft left two identical
 * revisions; the buttons wait for the server's answer (RM-786, B40-17).
 */
const busy = ref(false)
const once = {
  preserveScroll: true,
  onStart: () => (busy.value = true),
  onFinish: () => (busy.value = false),
}

function saveDraft() {
  if (busy.value) return
  router.post(base(), { ...draft }, once)
}

function previewOn(revisionId, version) {
  const query = new URLSearchParams({ preview: revisionId })

  if (version) {
    query.set('version', version)
  }

  // 🛑 The page keeps its state: a preview rebuilt it, and the editor's unsaved
  // tokens went back to the live ones without a word (RM-786, B40-13).
  router.get(`${base()}?${query.toString()}`, {}, { preserveScroll: true, preserveState: true })
}

function publish(revisionId) {
  if (busy.value) return
  router.post(`${base()}/revisions/${revisionId}/publish`, { ...publishing }, once)
}

function sendUpload() {
  if (busy.value) return
  router.post(`${base()}/assets`, { ...upload, file: file.value }, { ...once, forceFormData: true })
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

// The words that differ by rung; a project's are the defaults.
const intro = computed(() => props.t[`intro_after_${props.scope}`] ?? props.t.intro_after)
const noRevisions = computed(() => props.t[`no_revisions_${props.scope}`] ?? props.t.no_revisions)
</script>

<template>
  <PageBody>
    <PageHeader :title="t.title" :intro="`${t.intro_before} ${subject}. ${intro}`" />

    <PageNotice v-if="status" tone="success" data-testid="theme-status">{{ status }}</PageNotice>

    <div class="flex flex-wrap items-start gap-6">
      <!-- ───────────────────────────────────────────── SPEC 8.14.6's draft -->
      <PagePanel :title="t.draft" class="min-w-0 flex-[3_1_30rem]" data-testid="theme-draft">
        <form class="flex flex-col gap-4" @submit.prevent="saveDraft">
          <LabelledField id="theme-tokens" v-slot="{ id }" :label="t.tokens">
            <p id="theme-tokens-help" class="text-muted-foreground text-sm [&_code]:font-mono">
              <CodedText :text="t.tokens_help" />
            </p>
            <Textarea
              :id="id"
              v-model="draft.tokens"
              rows="12"
              class="font-mono"
              :aria-invalid="errors.tokens ? 'true' : 'false'"
              :aria-describedby="
                errors.tokens ? 'theme-tokens-help theme-tokens-error' : 'theme-tokens-help'
              "
              spellcheck="false"
            />
            <p
              v-if="errors.tokens"
              id="theme-tokens-error"
              :lang="refusalLang(errors.tokens)"
              role="alert"
              class="text-destructive text-sm"
              data-testid="theme-tokens-error"
            >
              {{ errors.tokens }}
            </p>
          </LabelledField>

          <LabelledField
            v-if="versions.length"
            id="theme-version"
            v-slot="{ id }"
            :label="t.preview_version"
            class="max-w-xs"
          >
            <NativeSelect :id="id" v-model="draft.version">
              <option
                v-for="version in versions"
                :key="`${version.language}/${version.slug}`"
                :value="version.slug"
              >
                {{ version.slug }} ({{ version.language }})
              </option>
            </NativeSelect>
          </LabelledField>

          <details class="text-sm">
            <summary
              class="text-primary focus-visible:outline-ring inline-flex min-h-11 cursor-pointer items-center font-semibold focus-visible:outline-2 focus-visible:outline-offset-2"
            >
              {{ t.token_names }}
            </summary>
            <p class="bg-muted mt-1 rounded-md p-3 font-mono text-xs break-words">
              {{ token_names.join(', ') }}
            </p>
          </details>

          <div>
            <Button type="submit" :disabled="busy" data-testid="save-draft">{{
              t.save_draft
            }}</Button>
          </div>
        </form>
      </PagePanel>

      <!-- ────────────────────────────────────────────────────── revisions -->
      <PagePanel
        :title="t.revisions"
        flush
        class="min-w-0 flex-[2_1_24rem]"
        data-testid="theme-revisions"
      >
        <p v-if="revisions.length === 0" class="text-muted-foreground p-5 text-sm">
          {{ noRevisions }}
        </p>
        <Table v-else :label="t.revisions" class="min-w-[24rem]">
          <caption class="sr-only">
            {{
              t.revisions_caption
            }}
          </caption>
          <thead>
            <tr>
              <th scope="col">{{ t.col_revision }}</th>
              <th scope="col">{{ t.col_state }}</th>
              <th scope="col">{{ t.col_contrast }}</th>
              <th scope="col">
                <span class="sr-only">{{ t.col_actions }}</span>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="revision in revisions" :key="revision.id">
              <td class="tabular-nums">{{ revision.revision_number }}</td>
              <td>
                <StatusBadge :tone="STATE_TONES[revision.state] ?? 'neutral'" :icon="false">
                  {{ revision.state }}
                </StatusBadge>
              </td>
              <td>
                <StatusBadge
                  v-if="revision.contrast_verdict"
                  :tone="VERDICT_TONES[revision.contrast_verdict] ?? 'neutral'"
                >
                  {{ revision.contrast_verdict
                  }}<template v-if="revision.contrast_override"> {{ t.overridden }}</template>
                </StatusBadge>
              </td>
              <td class="text-right">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  @click="previewOn(revision.id, draft.version)"
                >
                  <Eye aria-hidden="true" />
                  {{ t.preview }}
                  <span class="sr-only">{{ revision.revision_number }}</span>
                </Button>
              </td>
            </tr>
          </tbody>
        </Table>
        <p
          v-if="revisions_total > revisions.length"
          class="text-muted-foreground px-5 pb-4 text-sm"
          data-testid="theme-revisions-limited"
        >
          {{ t.revisions_limited.replace(':total', revisions_total) }}
        </p>
      </PagePanel>
    </div>

    <!-- ─────────────────────────────────────────── SPEC 8.14.6's preview -->
    <PagePanel
      v-if="preview"
      :title="
        preview.version
          ? `${t.preview_title} ${fill(t.preview_on, { version: preview.version })}`
          : t.preview_title
      "
      flush
      data-testid="theme-preview"
    >
      <template #intro>
        {{ t.stylesheet }}
        <ExternalLink :href="preview.branding.theme.stylesheet" class="break-all underline">{{
          preview.branding.theme.stylesheet
        }}</ExternalLink>
      </template>

      <div class="p-5">
        <div
          class="flex flex-wrap items-center gap-3 rounded-md border p-4 text-sm"
          :style="{
            background: previewColour('color.surface.page') ?? 'transparent',
            color: previewColour('color.text.primary') ?? 'inherit',
          }"
          data-testid="theme-swatch"
        >
          <span class="font-semibold">{{ previewColour('brand.name') ?? subject }}</span>
          <span
            class="rounded-md px-3 py-1.5 font-semibold"
            :style="{
              background: previewColour('color.brand.primary') ?? 'transparent',
              color: previewColour('color.brand.on-primary') ?? 'inherit',
            }"
          >
            {{ t.primary }}
          </span>
        </div>
      </div>

      <div class="border-t">
        <Table :label="t.resolved_tokens" class="min-w-[32rem]">
          <caption class="sr-only">
            {{
              t.resolved_tokens
            }}
          </caption>
          <thead>
            <tr>
              <th scope="col">{{ t.col_token }}</th>
              <th scope="col">{{ t.col_light }}</th>
              <th scope="col">{{ t.col_dark }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in previewRows" :key="row.name">
              <td class="font-mono">{{ row.name }}</td>
              <td class="font-mono break-all">{{ row.light }}</td>
              <td class="font-mono break-all">{{ row.dark }}</td>
            </tr>
          </tbody>
        </Table>
      </div>

      <form
        v-if="preview.state === 'draft'"
        class="flex flex-col gap-4 border-t p-5"
        @submit.prevent="publish(preview.revision)"
      >
        <CheckField v-model="publishing.override_contrast" :help="t.override_help">
          {{ t.override_contrast }}
        </CheckField>
        <LabelledField
          v-if="publishing.override_contrast"
          id="theme-reason"
          v-slot="{ id, field }"
          :label="t.reason"
          :error="errors.reason"
          class="max-w-xl"
        >
          <Input :id="id" v-model="publishing.reason" v-bind="field" type="text" required />
        </LabelledField>
        <p
          v-if="errors.publish"
          :lang="refusalLang(errors.publish)"
          role="alert"
          class="text-destructive text-sm"
          data-testid="theme-publish-error"
        >
          {{ errors.publish }}
        </p>
        <div>
          <Button type="submit" :disabled="busy" data-testid="publish-revision">{{
            t.publish
          }}</Button>
        </div>
      </form>
    </PagePanel>

    <!-- ───────────────────────────────────────────── SPEC 8.14.11's upload -->
    <PagePanel :title="t.assets" :intro="t.assets_intro" data-testid="theme-assets">
      <form class="flex flex-wrap items-end gap-4" @submit.prevent="sendUpload">
        <LabelledField
          id="asset-kind"
          v-slot="{ id, field }"
          :label="t.kind"
          :error="errors.kind"
          class="min-w-0 flex-[1_1_9rem]"
        >
          <NativeSelect :id="id" v-model="upload.kind" v-bind="field">
            <option v-for="kind in asset_kinds" :key="kind" :value="kind">{{ kind }}</option>
          </NativeSelect>
        </LabelledField>
        <LabelledField
          id="asset-label"
          v-slot="{ id, field }"
          :label="t.label"
          :error="errors.label"
          class="min-w-0 flex-[2_1_12rem]"
        >
          <Input
            :id="id"
            v-model="upload.label"
            v-bind="field"
            type="text"
            required
            maxlength="120"
          />
        </LabelledField>
        <LabelledField
          id="asset-file"
          v-slot="{ id }"
          :label="t.file"
          class="min-w-0 flex-[2_1_14rem]"
        >
          <Input :id="id" type="file" class="py-2" @change="chooseFile" />
        </LabelledField>
        <Button type="submit" :disabled="busy" data-testid="upload-asset">
          <Upload aria-hidden="true" />
          {{ t.upload }}
        </Button>
      </form>
      <p
        v-if="errors.file"
        :lang="refusalLang(errors.file)"
        role="alert"
        class="text-destructive mt-3 text-sm"
        data-testid="theme-file-error"
      >
        {{ errors.file }}
      </p>
      <ul v-if="assets.length" class="mt-5 divide-y rounded-md border text-sm">
        <li
          v-for="asset in assets"
          :key="asset.id"
          class="flex flex-wrap items-baseline gap-x-3 gap-y-1 px-4 py-2.5"
        >
          <strong class="font-semibold">{{ asset.label }}</strong>
          <span class="text-muted-foreground">{{ asset.kind }}, {{ asset.media_type }}</span>
          <code class="font-mono text-xs break-all" data-testid="asset-token-value">{{
            asset.kind === 'font' ? `asset:${asset.id}` : asset.id
          }}</code>
        </li>
      </ul>
    </PagePanel>
  </PageBody>
</template>
