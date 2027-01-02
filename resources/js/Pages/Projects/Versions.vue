<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  A project's versions (§8.6, §17 P48 D2; RM-319): the list, and everything a
  person may do to a version, uploading a built site included.

  The page collects and asks; `App\Versions\VersionOperations` and
  `App\Artifacts\Publisher` decide. A refusal comes back in words on the
  field it is about.

  - 🛑 **One menu a row, and what it offers is what this person may do**
    (`may`). A button that would answer 404 is not drawn. The route checks
    again whatever the page showed.
  - A published version's name is the link to where it is read, for anyone
    who can see the list.
  - 🛑 **Deleting asks first, by name** (WCAG 3.3.4). It discards every build
    published under the version and cannot be undone.
  - 🛑 **Focus goes back to where the person was** when a panel closes
    (WCAG 2.4.3). The panels open from a menu that has already closed, so the
    kit has no trigger to return to and the page names one.
-->
<script setup>
import { Head, router, useForm } from '@inertiajs/vue3'
import {
  Ban,
  CircleCheck,
  CircleDashed,
  Ellipsis,
  EyeOff,
  Globe,
  Hammer,
  Lock,
  Pin,
  Plus,
  Star,
  Upload,
  UserRound,
  Users,
} from '@lucide/vue'
import { computed, nextTick, ref } from 'vue'
import CodedText from '@/Components/CodedText.vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import ExternalLink from '@/Components/ExternalLink.vue'
import FormField from '@/Components/FormField.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/Components/ui/alert-dialog'
import { Button, buttonVariants } from '@/Components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/Components/ui/dropdown-menu'
import { Input } from '@/Components/ui/input'
import { NativeSelect } from '@/Components/ui/native-select'
import { RadioGroup, RadioGroupItem } from '@/Components/ui/radio-group'
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetHeader,
  SheetTitle,
} from '@/Components/ui/sheet'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  nav: { type: Object, required: true },
  organisation: { type: Object, required: true },
  project: { type: Object, required: true },
  versions: { type: Array, required: true },
  may: { type: Object, required: true },
  levels: { type: Array, required: true },
  upload_limit_megabytes: { type: Number, required: true },
  // SPEC 8.5.3's build schedules (RM-418), each with its next run in its own zone.
  schedules: { type: Array, default: () => [] },
  status: { type: String, default: null },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

/* An icon for each visibility level, beside its name and never instead of it. */
const LEVEL_ICONS = { public: Globe, authenticated: UserRound, members: Users, restricted: Lock }

/* The kinds a person may create. `preview` is made by a pull request (§8.20.1). */
const CREATABLE_KINDS = ['channel', 'release']

const base = computed(() => `/o/${props.organisation.slug}/projects/${props.project.slug}/versions`)
const mayAnything = computed(
  () => props.may.update || props.may.publish || props.may.visibility || props.may.rollback,
)
// The menu holds what changes a version. Somebody who may only upload has the
// upload button and no menu, so no menu ever opens empty.
const hasMenu = computed(() => props.may.update || props.may.visibility || props.may.rollback)

/* Published, switched on with nothing in it, or switched off: one word each. */
function stateOf(version) {
  if (!version.active) return { key: 'off', tone: 'neutral', icon: Ban }
  if (version.published) return { key: 'published', tone: 'success', icon: CircleCheck }

  return { key: 'empty', tone: 'warning', icon: CircleDashed }
}

// ── The panel: one at a time, for the one version it was opened on ──────────
const panel = ref(null) // { kind: 'add' | 'upload' | 'rename' | 'reading', version }
// The version the question is about, and whether the question is showing.
// 🛑 Two things, not one. Pressing the dialog's own button closes it, and a
// page that forgot the version on closing would have nothing left to delete
// by the time its own handler ran.
const deleting = ref(null)
const asking = ref(false)
// A selector for the control that opened the panel, to give focus back to.
const opener = ref(null)

const addForm = useForm({ slug: '', kind: 'channel', language: 'en' })
const uploadForm = useForm({ archive: null })
const renameForm = useForm({ slug: '' })
const readingForm = useForm({ visibility: '' })
// SPEC 8.8.5's rollback (RM-812), with the reason the pin carries.
const rollbackForm = useForm({ reason: '' })

function open(kind, version = null) {
  opener.value = !version
    ? '[data-add-version]'
    : kind === 'upload'
      ? `[data-version-upload="${version.uuid}"]`
      : `[data-version-actions="${version.uuid}"]`

  if (kind === 'upload') {
    uploadForm.reset()
    uploadForm.clearErrors()
  }
  if (kind === 'rename') {
    renameForm.slug = version.slug
    renameForm.clearErrors()
  }
  if (kind === 'reading') {
    readingForm.visibility = version.visibility
    readingForm.clearErrors()
  }
  if (kind === 'rollback') {
    rollbackForm.reset()
    rollbackForm.clearErrors()
  }

  panel.value = { kind, version }
}

function close() {
  panel.value = null
  opener.value = null
}

function askToDelete(version) {
  opener.value = `[data-version-actions="${version.uuid}"]`
  deleting.value = version
  asking.value = true
}

/* The control that opened it, or the page's first action when that row has gone. */
function focusOpener() {
  const target =
    (opener.value ? document.querySelector(opener.value) : null) ??
    document.querySelector('[data-add-version]')

  if (target instanceof HTMLElement) target.focus()

  return target instanceof HTMLElement
}

function returnFocus(event) {
  if (focusOpener()) event.preventDefault()
}

const panelTitle = computed(() => {
  if (!panel.value) return ''
  const version = panel.value.version?.slug

  return {
    add: props.t.add,
    upload: fill(props.t.upload_title, { version }),
    rename: fill(props.t.rename_title, { version }),
    reading: fill(props.t.reading_title, { version }),
    rollback: fill(props.t.rollback_title, { version }),
  }[panel.value.kind]
})

const submitted = { preserveScroll: true, onSuccess: close }

function add() {
  addForm.post(base.value, { ...submitted, onSuccess: () => (close(), addForm.reset()) })
}

function chooseArchive(event) {
  uploadForm.archive = event.target.files?.[0] ?? null
}

function upload() {
  uploadForm.post(`${base.value}/${panel.value.version.uuid}/uploads`, {
    ...submitted,
    forceFormData: true,
  })
}

function rename() {
  renameForm.patch(`${base.value}/${panel.value.version.uuid}`, submitted)
}

function saveReading() {
  readingForm.put(`${base.value}/${panel.value.version.uuid}/visibility`, submitted)
}

function rollBack() {
  rollbackForm.post(`${base.value}/${panel.value.version.uuid}/rollback`, submitted)
}

// ── What needs no form: one press, and the server's answer above the list ───
const refusal = ref(null)

/*
 * The version a request is in flight for. A double click on Build now sent two
 * requests, a stray build request and a needless job; its buttons wait for the
 * answer (RM-786, B40-17).
 */
const busy = ref(null)

function act(method, url, data = {}, busyFor = null) {
  if (busyFor !== null && busy.value === busyFor) return
  refusal.value = null

  // RM-706: the control pressed keeps the focus while it is still on the page.
  const pressed = document.activeElement

  const options = {
    preserveScroll: true,
    onStart: () => (busy.value = busyFor),
    onFinish: () => (busy.value = null),
    onError: (errors) => (refusal.value = Object.values(errors)[0] ?? null),
    /*
     * A deleted version's row has gone, and focus must not be left on
     * nothing. Every other action leaves the control where it was, so it
     * keeps the focus; moving it sent the page to 'Add version' at the top
     * after every Build now (RM-706).
     */
    onSuccess: () =>
      nextTick(() => {
        if (method === 'delete' || !(pressed instanceof HTMLElement) || !pressed.isConnected) {
          focusOpener()
        }
      }),
  }

  if (method === 'delete') {
    router.delete(url, options)
  } else {
    router[method](url, data, options)
  }
}

function makeDefault(version) {
  act('put', `${base.value}/${version.uuid}/default`)
}

function setActive(version, active) {
  act('patch', `${base.value}/${version.uuid}`, { active })
}

function setListed(version, listed) {
  act('patch', `${base.value}/${version.uuid}`, { listed })
}

// §8.8.7's held changes (RM-366): a `manual` version's change waits for somebody to decide it.
const held = computed(() => props.versions.filter((version) => version.held))

// RM-554: the change on the page is the one decided; a newer one is refused.
function approveHeld(version) {
  act('post', `${base.value}/${version.uuid}/held-change/approve`, { event: version.held?.event })
}

function rejectHeld(version) {
  act('post', `${base.value}/${version.uuid}/held-change/reject`, { event: version.held?.event })
}

// RM-408: "Build now", offered only where a build can start.
// SPEC 8.8.5: releasing the pin is its own deliberate act, as the API's DELETE .../pin is.
function unpin(version) {
  act('delete', `${base.value}/${version.uuid}/pin`, {}, version.uuid)
}

function buildNow(version) {
  act('post', `${base.value}/${version.uuid}/build`, {}, version.uuid)
}

// ── SPEC 8.5.3's schedules (RM-418): the API's, through the same service ────
const scheduleForm = useForm({ version: '', cron_expression: '', timezone: 'UTC' })
const schedulesBase = computed(
  () => `/o/${props.organisation.slug}/projects/${props.project.slug}/schedules`,
)

function addSchedule() {
  scheduleForm.post(schedulesBase.value, {
    preserveScroll: true,
    onSuccess: () => scheduleForm.reset('cron_expression'),
  })
}

function removeSchedule(schedule) {
  act('delete', `${schedulesBase.value}/${schedule.uuid}`)
}

function destroy() {
  asking.value = false

  if (deleting.value) act('delete', `${base.value}/${deleting.value.uuid}`)
}
</script>

<template>
  <Head :title="`${t.title} — ${project.name}`" />

  <ProjectFrame :nav="nav" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro">
      <Button v-if="may.update" type="button" data-add-version @click="open('add')">
        <Plus aria-hidden="true" />
        {{ t.add }}
      </Button>
    </PageHeader>

    <PageNotice v-if="status" tone="success" data-testid="versions-status">{{ status }}</PageNotice>
    <PageNotice v-if="refusal" tone="danger" role="alert" data-testid="versions-refusal">
      {{ refusal }}
    </PageNotice>
    <PageNotice v-if="!mayAnything" role="note">{{ t.no_changes }}</PageNotice>

    <PagePanel
      v-if="held.length"
      :title="t.held_title"
      :intro="t.held_intro"
      data-testid="held-changes"
    >
      <ul class="flex flex-col gap-3">
        <li
          v-for="version in held"
          :key="version.uuid"
          class="border-warning/50 bg-warning-subtle flex flex-wrap items-center justify-between gap-3 rounded-md border p-3 text-sm"
          :data-held="version.slug"
        >
          <span class="min-w-0 break-words">
            {{ fill(t.held_row, { version: version.slug }) }}
          </span>
          <span class="flex flex-wrap gap-2">
            <Button
              type="button"
              size="sm"
              :data-held-approve="version.slug"
              @click="approveHeld(version)"
            >
              {{ t.held_approve }}
            </Button>
            <ConfirmButton
              :label="t.held_reject"
              :question="fill(t.held_reject_question, { version: version.slug })"
              :cancel="t.cancel"
              :data-held-reject="version.slug"
              @confirm="rejectHeld(version)"
            />
          </span>
        </li>
      </ul>
    </PagePanel>

    <PagePanel :title="t.list" flush>
      <p v-if="versions.length === 0" class="text-muted-foreground p-5">{{ t.empty }}</p>
      <Table v-else :label="t.list" class="min-w-[48rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[32%]">{{ t.col_version }}</th>
            <th scope="col" class="w-[12%]">{{ t.col_language }}</th>
            <th scope="col" class="w-[20%]">{{ t.col_state }}</th>
            <th scope="col" class="w-[18%]">{{ t.col_reading }}</th>
            <th v-if="mayAnything" scope="col" class="w-[18%] text-right">
              {{ t.col_actions }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="version in versions" :key="version.uuid" :data-version-row="version.slug">
            <th scope="row">
              <span class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                <ExternalLink
                  v-if="version.url"
                  :href="version.url"
                  :aria-label="fill(t.read_named, { version: version.slug })"
                  class="font-mono font-semibold break-all"
                  data-version-read
                  >{{ version.slug }}</ExternalLink
                >
                <code v-else class="font-mono font-semibold break-all">{{ version.slug }}</code>
                <StatusBadge
                  v-if="version.is_default"
                  tone="info"
                  :icon="Star"
                  data-version-default
                >
                  {{ t.default }}
                </StatusBadge>
              </span>
              <span class="text-muted-foreground mt-1 block text-[0.8125rem] font-normal">
                {{ t.kind_names?.[version.kind] ?? version.kind }}
                <template v-if="version.follows">
                  ·
                  <CodedText :text="fill(t.follows, { ref: '`' + version.follows + '`' })" />
                </template>
              </span>
            </th>
            <td>
              <code class="font-mono">{{ version.language }}</code>
            </td>
            <td>
              <span class="flex flex-wrap gap-1.5">
                <StatusBadge
                  :tone="stateOf(version).tone"
                  :icon="stateOf(version).icon"
                  :data-version-state="stateOf(version).key"
                >
                  {{ t.states?.[stateOf(version).key] }}
                </StatusBadge>
                <StatusBadge v-if="!version.listed" tone="neutral" :icon="EyeOff">
                  {{ t.hidden }}
                </StatusBadge>
                <StatusBadge v-if="version.pinned" tone="warning" :icon="Pin" data-version-pinned>
                  {{ t.pinned }}
                </StatusBadge>
              </span>
              <span
                v-if="version.pinned && version.pinned_reason"
                class="text-muted-foreground mt-1 block text-[0.8125rem] break-words"
                :data-version-pin-reason="version.uuid"
              >
                {{ fill(t.pinned_because, { reason: version.pinned_reason }) }}
              </span>
            </td>
            <td>
              <StatusBadge tone="neutral" :icon="LEVEL_ICONS[version.visibility] ?? Lock">
                {{ t.level_names?.[version.visibility] ?? version.visibility }}
              </StatusBadge>
            </td>
            <td v-if="mayAnything" class="text-right">
              <span class="inline-flex items-center justify-end gap-2">
                <Button
                  v-if="may.publish"
                  type="button"
                  variant="outline"
                  size="sm"
                  :aria-label="fill(t.upload_title, { version: version.slug })"
                  :data-version-upload="version.uuid"
                  @click="open('upload', version)"
                >
                  <Upload aria-hidden="true" />
                  {{ t.upload }}
                </Button>
                <Button
                  v-if="version.buildable"
                  type="button"
                  variant="outline"
                  size="sm"
                  :aria-label="fill(t.build_now_label, { version: version.slug })"
                  :data-version-build="version.uuid"
                  :disabled="busy === version.uuid"
                  @click="buildNow(version)"
                >
                  <Hammer aria-hidden="true" />
                  {{ t.build_now }}
                </Button>
                <DropdownMenu v-if="hasMenu">
                  <DropdownMenuTrigger as-child>
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon"
                      :aria-label="fill(t.actions_for, { version: version.slug })"
                      :data-version-actions="version.uuid"
                    >
                      <Ellipsis aria-hidden="true" />
                    </Button>
                  </DropdownMenuTrigger>
                  <DropdownMenuContent
                    align="end"
                    class="w-64 max-w-[calc(100vw-1.5rem)]"
                    data-version-menu
                  >
                    <template v-if="may.update">
                      <DropdownMenuItem
                        v-if="!version.is_default && version.active"
                        data-action="default"
                        @select="makeDefault(version)"
                      >
                        {{ t.make_default }}
                      </DropdownMenuItem>
                      <DropdownMenuItem data-action="rename" @select="open('rename', version)">
                        {{ t.rename }}
                      </DropdownMenuItem>
                      <DropdownMenuItem
                        :data-action="version.active ? 'switch-off' : 'switch-on'"
                        @select="setActive(version, !version.active)"
                      >
                        {{ version.active ? t.switch_off : t.switch_on }}
                      </DropdownMenuItem>
                      <DropdownMenuItem
                        :data-action="version.listed ? 'hide' : 'show'"
                        @select="setListed(version, !version.listed)"
                      >
                        {{ version.listed ? t.hide : t.show }}
                      </DropdownMenuItem>
                    </template>
                    <DropdownMenuItem
                      v-if="may.visibility"
                      data-action="reading"
                      @select="open('reading', version)"
                    >
                      {{ t.change_reading }}
                    </DropdownMenuItem>
                    <template v-if="may.rollback && (version.published || version.pinned)">
                      <DropdownMenuSeparator />
                      <DropdownMenuItem
                        v-if="version.published"
                        data-action="rollback"
                        @select="open('rollback', version)"
                      >
                        {{ t.rollback }}
                      </DropdownMenuItem>
                      <DropdownMenuItem
                        v-if="version.pinned"
                        data-action="unpin"
                        @select="unpin(version)"
                      >
                        {{ t.unpin }}
                      </DropdownMenuItem>
                    </template>
                    <template v-if="may.update">
                      <DropdownMenuSeparator />
                      <DropdownMenuItem
                        variant="destructive"
                        data-action="delete"
                        @select="askToDelete(version)"
                      >
                        {{ t.delete }}
                      </DropdownMenuItem>
                    </template>
                  </DropdownMenuContent>
                </DropdownMenu>
              </span>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>

    <PagePanel :title="t.schedules" :intro="t.schedules_intro" data-testid="schedules">
      <p v-if="schedules.length === 0" class="text-muted-foreground text-sm">
        {{ t.schedules_empty }}
      </p>
      <ul v-else class="flex flex-col gap-2" data-testid="schedule-list">
        <li
          v-for="schedule in schedules"
          :key="schedule.uuid"
          class="flex flex-wrap items-center justify-between gap-3 rounded-md border p-3 text-sm"
          :data-schedule="schedule.uuid"
        >
          <span class="flex min-w-0 flex-col gap-1">
            <span class="font-medium break-words">
              {{ schedule.version ?? t.schedule_default_version }}
            </span>
            <span class="text-muted-foreground">
              <code class="font-mono">{{ schedule.cron_expression }}</code>
              · {{ schedule.timezone }} · {{ t.schedule_next_run }}:
              {{ schedule.next_run ?? t.schedule_none }}
            </span>
          </span>
          <ConfirmButton
            v-if="may.update"
            :label="t.schedule_remove"
            :question="
              fill(t.schedule_remove_question, {
                version: schedule.version ?? t.schedule_default_version,
                cron: schedule.cron_expression,
              })
            "
            :cancel="t.cancel"
            :data-schedule-remove="schedule.uuid"
            @confirm="removeSchedule(schedule)"
          />
        </li>
      </ul>
      <form
        v-if="may.update"
        class="mt-4 flex flex-col gap-4"
        data-testid="schedule-form"
        @submit.prevent="addSchedule"
      >
        <LabelledField
          id="schedule-version"
          v-slot="{ field }"
          :label="t.schedule_version"
          :error="scheduleForm.errors.version"
        >
          <NativeSelect v-bind="field" v-model="scheduleForm.version" name="version">
            <option value="">{{ t.schedule_default_version }}</option>
            <option v-for="version in versions" :key="version.uuid" :value="version.uuid">
              {{ version.slug }}
            </option>
          </NativeSelect>
        </LabelledField>
        <FormField
          v-model="scheduleForm.cron_expression"
          name="cron_expression"
          :label="t.schedule_cron"
          :help="t.schedule_cron_help"
          :error="scheduleForm.errors.cron_expression"
          required
          maxlength="120"
          autocomplete="off"
          autocapitalize="none"
          spellcheck="false"
          class="[&_input]:font-mono"
        />
        <FormField
          v-model="scheduleForm.timezone"
          name="timezone"
          :label="t.schedule_timezone"
          :help="t.schedule_timezone_help"
          :error="scheduleForm.errors.timezone"
          required
          maxlength="64"
          autocomplete="off"
          autocapitalize="none"
          spellcheck="false"
        />
        <div>
          <Button type="submit" :disabled="scheduleForm.processing">
            {{ t.schedule_add }}
          </Button>
        </div>
      </form>
    </PagePanel>

    <!-- ─────────────────────────────── Add, upload, rename, who can read ── -->
    <Sheet :open="panel !== null" @update:open="(value) => value || close()">
      <SheetContent
        :close-label="t.close"
        class="w-full gap-0 overflow-y-auto sm:max-w-md"
        data-version-panel
        @close-auto-focus="returnFocus"
      >
        <SheetHeader class="border-b p-5 pr-12">
          <SheetTitle>{{ panelTitle }}</SheetTitle>
          <SheetDescription v-if="panel?.kind === 'upload'" class="[&_code]:font-mono">
            <CodedText :text="fill(t.upload_intro, { megabytes: upload_limit_megabytes })" />
          </SheetDescription>
          <SheetDescription v-else-if="panel?.kind === 'rename'">
            {{ t.rename_help }}
          </SheetDescription>
          <SheetDescription v-else-if="panel?.kind === 'add'">{{ t.add_help }}</SheetDescription>
          <SheetDescription v-else-if="panel?.kind === 'rollback'">
            {{ t.rollback_help }}
          </SheetDescription>
          <SheetDescription v-else>{{ t.reading_help }}</SheetDescription>
        </SheetHeader>

        <form
          v-if="panel?.kind === 'add'"
          class="flex flex-col gap-5 p-5"
          data-testid="add-version"
          @submit.prevent="add"
        >
          <FormField
            v-model="addForm.slug"
            name="version-slug"
            :label="t.slug"
            :error="addForm.errors.slug"
            required
            maxlength="80"
            autocomplete="off"
            autocapitalize="none"
            spellcheck="false"
            class="[&_input]:font-mono"
          />
          <p class="text-muted-foreground -mt-3 text-sm [&_code]:font-mono">
            <CodedText :text="t.slug_help" />
          </p>
          <LabelledField
            id="version-kind"
            v-slot="{ field }"
            :label="t.kind"
            :error="addForm.errors.kind"
          >
            <NativeSelect v-bind="field" v-model="addForm.kind" name="kind">
              <option v-for="kind in CREATABLE_KINDS" :key="kind" :value="kind">
                {{ t.kind_names?.[kind] ?? kind }}
              </option>
            </NativeSelect>
          </LabelledField>
          <p class="text-muted-foreground -mt-3 text-sm [&_code]:font-mono">
            <CodedText :text="t.kind_help" />
          </p>
          <FormField
            v-model="addForm.language"
            name="version-language"
            :label="t.language"
            :error="addForm.errors.language"
            required
            maxlength="16"
            autocomplete="off"
            autocapitalize="none"
            spellcheck="false"
            class="[&_input]:font-mono"
          />
          <p class="text-muted-foreground -mt-3 text-sm [&_code]:font-mono">
            <CodedText :text="t.language_help" />
          </p>
          <div class="flex flex-wrap gap-3">
            <Button type="submit" :disabled="addForm.processing">{{ t.create }}</Button>
            <Button type="button" variant="outline" @click="close">{{ t.cancel }}</Button>
          </div>
        </form>

        <form
          v-else-if="panel?.kind === 'upload'"
          class="flex flex-col gap-5 p-5"
          data-testid="upload-build"
          @submit.prevent="upload"
        >
          <LabelledField
            id="archive"
            v-slot="{ field }"
            :label="t.archive"
            :error="uploadForm.errors.archive"
          >
            <Input
              v-bind="field"
              type="file"
              name="archive"
              required
              accept=".zip,.tar,.tar.gz,.tgz"
              class="h-auto min-h-11 py-2"
              @change="chooseArchive"
            />
          </LabelledField>
          <div
            v-if="uploadForm.progress"
            class="flex flex-col gap-1.5"
            data-testid="upload-progress"
          >
            <label for="upload-progress" class="text-sm font-medium">{{ t.uploading }}</label>
            <progress
              id="upload-progress"
              class="accent-primary h-2 w-full"
              max="100"
              :value="uploadForm.progress.percentage"
            />
          </div>
          <div class="flex flex-wrap gap-3">
            <Button type="submit" :disabled="uploadForm.processing || !uploadForm.archive">
              <Upload aria-hidden="true" />
              {{ t.upload_submit }}
            </Button>
            <Button type="button" variant="outline" @click="close">{{ t.cancel }}</Button>
          </div>
        </form>

        <form
          v-else-if="panel?.kind === 'rename'"
          class="flex flex-col gap-5 p-5"
          data-testid="rename-version"
          @submit.prevent="rename"
        >
          <FormField
            v-model="renameForm.slug"
            name="rename-slug"
            :label="t.slug"
            :error="renameForm.errors.slug"
            required
            maxlength="80"
            autocomplete="off"
            autocapitalize="none"
            spellcheck="false"
            class="[&_input]:font-mono"
          />
          <div class="flex flex-wrap gap-3">
            <Button type="submit" :disabled="renameForm.processing">{{ t.rename_submit }}</Button>
            <Button type="button" variant="outline" @click="close">{{ t.cancel }}</Button>
          </div>
        </form>

        <form
          v-else-if="panel?.kind === 'reading'"
          class="flex flex-col gap-5 p-5"
          data-testid="version-reading"
          @submit.prevent="saveReading"
        >
          <RadioGroup v-model="readingForm.visibility" :aria-label="panelTitle" class="gap-4">
            <div v-for="level in levels" :key="level" class="flex items-start gap-3">
              <RadioGroupItem
                :id="`reading-${level}`"
                :value="level"
                :aria-describedby="`reading-${level}-help`"
              />
              <div class="min-w-0 pt-px text-sm">
                <label :for="`reading-${level}`" class="flex items-center gap-2 font-semibold">
                  <component
                    :is="LEVEL_ICONS[level] ?? Lock"
                    class="text-muted-foreground size-4"
                    aria-hidden="true"
                  />
                  {{ t.level_names?.[level] ?? level }}
                </label>
                <p :id="`reading-${level}-help`" class="text-muted-foreground">
                  {{ t.level_help?.[level] }}
                </p>
              </div>
            </div>
          </RadioGroup>
          <p v-if="readingForm.errors.visibility" role="alert" class="text-destructive text-sm">
            {{ readingForm.errors.visibility }}
          </p>
          <div class="flex flex-wrap gap-3">
            <Button type="submit" :disabled="readingForm.processing">{{ t.reading_submit }}</Button>
            <Button type="button" variant="outline" @click="close">{{ t.cancel }}</Button>
          </div>
        </form>

        <form
          v-else-if="panel?.kind === 'rollback'"
          class="flex flex-col gap-5 p-5"
          data-testid="rollback-version"
          @submit.prevent="rollBack"
        >
          <FormField
            v-model="rollbackForm.reason"
            name="reason"
            :label="t.rollback_reason"
            :help="t.rollback_reason_help"
            :error="rollbackForm.errors.reason || rollbackForm.errors.rollback"
            maxlength="255"
            autocomplete="off"
          />
          <div class="flex flex-wrap gap-3">
            <Button type="submit" variant="destructive" :disabled="rollbackForm.processing">
              {{ t.rollback_submit }}
            </Button>
            <Button type="button" variant="outline" @click="close">{{ t.cancel }}</Button>
          </div>
        </form>
      </SheetContent>
    </Sheet>

    <!-- ─────────────────────────────────────────── WCAG 3.3.4: ask first ── -->
    <AlertDialog :open="asking" @update:open="(value) => (asking = value)">
      <AlertDialogContent data-version-delete @close-auto-focus="returnFocus">
        <AlertDialogHeader>
          <AlertDialogTitle>{{
            fill(t.delete_title, { version: deleting?.slug ?? '' })
          }}</AlertDialogTitle>
          <AlertDialogDescription>{{ t.delete_body }}</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogCancel>{{ t.cancel }}</AlertDialogCancel>
          <AlertDialogAction
            :class="buttonVariants({ variant: 'destructive' })"
            data-testid="confirm"
            @click="destroy"
          >
            {{ t.delete_confirm }}
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  </PageBody>
</template>
