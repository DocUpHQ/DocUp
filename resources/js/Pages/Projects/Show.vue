<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { Head, router, useForm } from '@inertiajs/vue3'
import { Link } from '@inertiajs/vue3'
import { FlaskConical, TriangleAlert } from '@lucide/vue'
import { computed } from 'vue'
import BuildState from '@/Components/BuildState.vue'
import CheckField from '@/Components/CheckField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PageBody from '@/Components/PageBody.vue'
import InfoTip from '@/Components/InfoTip.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import { Button } from '@/Components/ui/button'
import { Card } from '@/Components/ui/card'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { Textarea } from '@/Components/ui/textarea'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  project: { type: Object, required: true },
  nav: { type: Object, required: true },

  // SPEC 8.7.11's composition rows. Each carries `reuse_warning` already
  // decided by App\Composition\CompositionSummary — this template renders
  // it and never recomputes it, so there is one place that knows what
  // `injected` costs.
  composition: { type: Array, default: () => [] },

  // SPEC 8.7.12's composition mode (RM-367): what the project uses, whether
  // this person may change it, and the mode just saved, for the notice.
  compositionMode: { type: String, default: 'mount' },
  mayChangeComposition: { type: Boolean, default: false },
  compositionModeSaved: { type: String, default: null },
  forkBuilds: { type: Boolean, default: false },
  forkBuildsSaved: { type: Boolean, default: null },
  anonymousBuildLogs: { type: Boolean, default: false },
  anonymousBuildLogsSaved: { type: Boolean, default: null },

  // SPEC 8.7.7: components whose own level still refuses readers this project
  // admits, decided by App\Composition\LockedComponents (RM-278).
  locked: { type: Array, default: () => [] },
  mayOpenComponents: { type: Boolean, default: false },
  opened: { type: Object, default: null },

  // SPEC 8.5.23: the latest builds, a queued one with its queue position and
  // estimated wait, computed by App\Builds\BuildProgress as the API's are.
  builds: { type: Array, default: () => [] },

  // SPEC 8.12.20's break-glass override (RM-239). Null unless the viewer is an
  // installation owner. The page offers the control and shows what is open;
  // App\Access\BreakGlass decides, and a refusal comes back as the form's
  // error with its identifier, so nothing here second-guesses the service.
  breakGlass: { type: Object, default: null },

  // The shared session status: the result of opening or closing emergency
  // access, which this page did not show (RM-784, B38-9).
  status: { type: String, default: null },

  // 🛑 SPEC 8.24.9: live pages whose hidden text was removed, counted only for
  // the project's administrators (zero for anyone else).
  hiddenText: { type: Number, default: 0 },

  // RM-368: whether this person may change the project's visibility, and
  // the level it was just changed to, for the notice after a change.
  mayChangeVisibility: { type: Boolean, default: false },
  visibilityChanged: { type: String, default: null },
  // RM-526: the operator lets a CDN keep public pages, so a change to private
  // needs a purge there as well.
  cdnPurgeTag: { type: String, default: null },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

/*
 * The ways on from this page, by the tab's key. `nav.items` holds only the
 * pages this person may open, so a button drawn from it is never a door that
 * answers 403.
 */
const tabs = computed(() => Object.fromEntries(props.nav.items.map((item) => [item.key, item])))

// SPEC 8.7.12's two modes, the default first (RM-367).
const MODES = ['mount', 'single_pass']
const compositionForm = useForm({ merge_policy: props.compositionMode })

function saveCompositionMode() {
  compositionForm.put(
    `/o/${props.organisation.slug}/projects/${props.project.slug}/composition-mode`,
    { preserveScroll: true },
  )
}

// SPEC 8.5.10's opt-in for pull requests from forks (RM-416), off by default.
const forkForm = useForm({ fork_builds_enabled: props.forkBuilds })

function saveForkBuilds() {
  forkForm.put(`/o/${props.organisation.slug}/projects/${props.project.slug}/fork-builds`, {
    preserveScroll: true,
  })
}

// SPEC 8.5.22's opt-in for anonymous readers of build logs (RM-845), off by default.
const logsForm = useForm({ anonymous_build_logs: props.anonymousBuildLogs })

function saveAnonymousBuildLogs() {
  logsForm.put(
    `/o/${props.organisation.slug}/projects/${props.project.slug}/anonymous-build-logs`,
    { preserveScroll: true },
  )
}

const openForm = useForm({ min_access: '' })

// §12.3's four levels, widest first, as the API accepts them.
const LEVELS = ['public', 'authenticated', 'members', 'restricted']
const visibilityForm = useForm({ visibility: props.project.visibility })

function saveVisibility() {
  visibilityForm.patch(`/o/${props.organisation.slug}/projects/${props.project.slug}/visibility`, {
    preserveScroll: true,
  })
}
const breakGlassForm = useForm({ reason: '' })

function openBreakGlass() {
  breakGlassForm.post(`/o/${props.organisation.slug}/projects/${props.project.slug}/break-glass`, {
    preserveScroll: true,
    onSuccess: () => breakGlassForm.reset(),
  })
}

// Closing takes no step-up and no confirmation: it narrows access, and a
// control harder to turn off than on is one nobody turns off.
function closeBreakGlass(uuid) {
  router.delete(`/o/${props.organisation.slug}/break-glass/${uuid}`, { preserveScroll: true })
}

function openComponent(component) {
  openForm
    .transform(() => ({ min_access: component.opens_to }))
    .put(
      `/o/${props.organisation.slug}/projects/${props.project.slug}/components/${component.component}/min-access`,
      { preserveScroll: true },
    )
}

function versionsOf(component) {
  return component.versions.map((version) => version.slug).join(', ')
}

function when(iso) {
  return new Date(iso).toLocaleString()
}

function wait(seconds) {
  if (seconds < 60) return props.t.wait_under_minute
  const minutes = Math.round(seconds / 60)
  return minutes === 1 ? props.t.wait_one_minute : fill(props.t.wait_minutes, { minutes })
}
</script>

<template>
  <Head :title="project.name" />
  <ProjectFrame :nav="nav" />
  <PageBody>
    <!--
      The project's name is in the header above, where the eye reads it. It is
      this page's heading too, so a screen reader's list of headings starts
      with it, and it is not drawn twice.
    -->
    <h1 class="sr-only">{{ project.name }}</h1>

    <PageNotice
      v-if="hiddenText > 0"
      tone="warning"
      role="note"
      :title="t.hidden_notice_title"
      data-testid="hidden-text-notice"
    >
      {{ fill(t.hidden_notice, { count: hiddenText.toLocaleString() }) }}
      <Link
        v-if="tabs.agents"
        :href="tabs.agents.href"
        class="text-primary font-semibold underline-offset-4 hover:underline"
      >
        {{ t.hidden_notice_link }}
      </Link>
    </PageNotice>

    <PageNotice
      v-if="status === 'break-glass-opened' || status === 'break-glass-closed'"
      tone="success"
      data-testid="break-glass-status"
    >
      {{ status === 'break-glass-opened' ? t.break_glass_opened : t.break_glass_closed }}
    </PageNotice>

    <PageNotice v-if="opened" tone="success" data-testid="component-opened">
      {{ fill(t.locked_opened, { name: opened.name }) }}
      <template v-if="opened.versions.length">
        {{ fill(t.locked_taken_down, { versions: opened.versions.join(', ') }) }}
      </template>
    </PageNotice>

    <Card
      v-if="locked.length"
      role="region"
      class="border-warning/50 bg-warning-subtle gap-3 p-5 text-sm"
      aria-labelledby="locked-title"
      data-testid="locked-components"
    >
      <h2 id="locked-title" class="text-warning flex items-center gap-2 text-base font-semibold">
        <TriangleAlert class="size-5 shrink-0" aria-hidden="true" />
        {{ t.locked }}
      </h2>
      <p>{{ t.locked_intro }}</p>
      <p v-if="openForm.errors.min_access" class="text-destructive font-medium" role="alert">
        {{ openForm.errors.min_access }}
      </p>
      <ul class="flex flex-col gap-4">
        <li v-for="component in locked" :key="component.component">
          <p>
            {{
              fill(t.locked_row, {
                name: component.name,
                level: t.levels[component.min_access],
                versions: versionsOf(component),
              })
            }}
          </p>
          <template v-if="mayOpenComponents">
            <p class="mt-1">
              {{ t.locked_consequence }}
              <template v-if="component.other_projects">
                {{ fill(t.locked_elsewhere, { count: component.other_projects }) }}
              </template>
            </p>
            <Button
              type="button"
              variant="outline"
              class="mt-2 h-auto min-h-11 py-2 text-left whitespace-normal"
              :disabled="openForm.processing"
              :data-testid="`open-${component.key}`"
              @click="openComponent(component)"
            >
              {{
                fill(t.locked_open, {
                  name: component.name,
                  level: t.levels[component.opens_to],
                })
              }}
            </Button>
          </template>
          <p v-else class="mt-1">{{ t.locked_ask }}</p>
        </li>
      </ul>
    </Card>

    <div class="flex flex-wrap items-start gap-6">
      <PagePanel :title="t.builds" flush class="min-w-0 flex-[2_1_32rem]" data-testid="builds">
        <template v-if="tabs.builds" #action>
          <Link
            :href="tabs.builds.href"
            class="text-primary text-sm font-semibold underline-offset-4 hover:underline"
          >
            {{ t.all_builds }}
          </Link>
        </template>
        <p v-if="!builds.length" class="text-muted-foreground p-5 text-sm">{{ t.no_builds }}</p>
        <Table v-else :label="t.builds" class="min-w-[32rem]">
          <thead>
            <tr>
              <th scope="col">{{ t.col_version }}</th>
              <th scope="col">{{ t.col_state }}</th>
              <th scope="col">{{ t.col_queue }}</th>
              <th scope="col">{{ t.col_started }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="build in builds" :key="build.id">
              <th scope="row">
                <code class="font-mono">{{ build.version }}</code>
              </th>
              <td>
                <!--
                  The link's name begins with the word it shows (WCAG 2.5.3):
                  somebody who speaks to their computer says what they see.
                -->
                <Link
                  v-if="tabs.builds"
                  :href="`${tabs.builds.href}/${build.id}`"
                  :aria-label="
                    fill(t.build_named, {
                      state: t.states?.[build.state] ?? build.state,
                      version: build.version,
                    })
                  "
                  class="inline-flex min-h-11 items-center"
                  :data-build-link="build.id"
                >
                  <BuildState :state="build.state" :labels="t.states" />
                </Link>
                <BuildState v-else :state="build.state" :labels="t.states" />
              </td>
              <td :data-testid="`queue-${build.id}`">
                <template v-if="build.queue_position !== null">
                  {{
                    build.estimated_wait_seconds === null ||
                    build.estimated_wait_seconds === undefined
                      ? fill(t.queue_position_unknown, {
                          position: build.queue_position,
                          running: build.running,
                        })
                      : fill(t.queue_position, {
                          position: build.queue_position,
                          running: build.running,
                          wait: wait(build.estimated_wait_seconds),
                        })
                  }}
                </template>
                <template v-else>-</template>
              </td>
              <td class="text-muted-foreground">
                <time v-if="build.started_at" :datetime="build.started_at">{{
                  when(build.started_at)
                }}</time>
                <template v-else>-</template>
              </td>
            </tr>
          </tbody>
        </Table>
      </PagePanel>

      <PagePanel :title="t.who_can_read" class="min-w-0 flex-[1_1_20rem]">
        <template v-if="tabs.access" #action>
          <Link
            :href="tabs.access.href"
            class="text-primary text-sm font-semibold underline-offset-4 hover:underline"
          >
            {{ t.change_access }}
          </Link>
        </template>
        <p v-if="project.description" class="text-muted-foreground mb-4 text-sm">
          {{ project.description }}
        </p>
        <dl
          class="grid grid-cols-[minmax(7rem,auto)_1fr] gap-x-4 gap-y-2.5 text-sm [&_dt]:text-muted-foreground"
        >
          <dt>{{ t.visibility }}</dt>
          <dd>{{ t.level_names?.[project.visibility] ?? project.visibility }}</dd>
          <dt>{{ t.inherits_roles }}</dt>
          <dd>{{ project.inherits_organisation_roles ? t.yes : t.no }}</dd>
        </dl>
        <PageNotice
          v-if="visibilityChanged"
          tone="success"
          class="mt-4"
          data-testid="visibility-changed"
        >
          {{
            fill(t.visibility_changed, {
              level: t.level_names?.[visibilityChanged] ?? visibilityChanged,
            })
          }}
        </PageNotice>
        <form
          v-if="mayChangeVisibility"
          class="mt-4 flex flex-wrap items-end gap-3"
          data-testid="visibility-form"
          @submit.prevent="saveVisibility"
        >
          <LabelledField
            v-slot="{ field }"
            :label="t.change_visibility"
            :help="
              cdnPurgeTag
                ? `${t.change_visibility_help} ${fill(t.change_visibility_cdn, { tag: cdnPurgeTag })}`
                : t.change_visibility_help
            "
            :error="visibilityForm.errors.visibility"
            class="min-w-0 flex-[1_1_12rem]"
          >
            <NativeSelect v-bind="field" v-model="visibilityForm.visibility" name="visibility">
              <option v-for="level in LEVELS" :key="level" :value="level">
                {{ t.level_names?.[level] ?? level }}
              </option>
            </NativeSelect>
          </LabelledField>
          <Button
            type="submit"
            variant="outline"
            :disabled="
              visibilityForm.processing || visibilityForm.visibility === project.visibility
            "
          >
            {{ t.save_visibility }}
          </Button>
        </form>
        <Button v-if="tabs['policy-simulator']" as-child variant="outline" class="mt-5 w-full">
          <Link :href="tabs['policy-simulator'].href">
            <FlaskConical aria-hidden="true" />
            {{ t.open_simulator }}
          </Link>
        </Button>
      </PagePanel>
    </div>

    <PagePanel v-if="composition.length" :title="t.composition">
      <ul class="grid gap-4 lg:grid-cols-2">
        <li
          v-for="mount in composition"
          :key="`${mount.version}-${mount.component}`"
          class="rounded-md border p-4 text-sm"
        >
          <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
            <span class="font-semibold break-words">{{ mount.component_name }}</span>
            <code class="text-muted-foreground font-mono text-xs">{{ mount.component }}</code>
          </div>
          <dl
            class="mt-3 grid grid-cols-[minmax(7rem,auto)_1fr] gap-x-4 gap-y-1.5 [&_dd]:min-w-0 [&_dd]:break-words [&_dt]:text-muted-foreground"
          >
            <dt class="flex items-center gap-1">
              {{ t.mount_version }}
              <InfoTip
                :label="fill(t.about_field, { field: t.mount_version })"
                :text="t.composition_help.version"
              />
            </dt>
            <dd>{{ mount.language }}/{{ mount.version }}</dd>
            <dt class="flex items-center gap-1">
              {{ t.mounted_at }}
              <InfoTip
                :label="fill(t.about_field, { field: t.mounted_at })"
                :text="t.composition_help.mounted_at"
              />
            </dt>
            <dd>
              {{ mount.mount_path === '' ? t.primary : `/${mount.mount_path}` }}
              <!-- SPEC 8.4.8 (RM-824): the repository's suggestion, offered and never applied. -->
              <span
                v-if="mount.suggested_mount_path"
                class="text-muted-foreground block text-xs"
                data-testid="suggested-mount-path"
              >
                {{ fill(t.suggested_mount_path, { path: `/${mount.suggested_mount_path}` }) }}
              </span>
            </dd>
            <dt class="flex items-center gap-1">
              {{ t.source }}
              <InfoTip
                :label="fill(t.about_field, { field: t.source })"
                :text="t.composition_help.source"
              />
            </dt>
            <dd>{{ mount.source_path === '' ? t.repository_root : (mount.source_path ?? '—') }}</dd>
            <!-- SPEC 8.7.7's ceiling, visible beside the mount it governs. -->
            <dt class="flex items-center gap-1">
              {{ t.min_access }}
              <InfoTip
                :label="fill(t.about_field, { field: t.min_access })"
                :text="t.composition_help.min_access"
              />
            </dt>
            <dd>{{ mount.min_access }}</dd>
            <dt class="flex items-center gap-1">
              {{ t.base_url_mode }}
              <InfoTip
                :label="fill(t.about_field, { field: t.base_url_mode })"
                :text="t.composition_help.base_url_mode"
              />
            </dt>
            <dd>{{ mount.base_url_mode }}</dd>
          </dl>
          <!--
            🛑 SPEC 8.7.11's required warning. Rendered from the server's
            own `reuse_warning`, so the condition and the wording live in
            one place and a layout tidy-up cannot quietly delete the rule.
          -->
          <p
            v-if="mount.reuse_warning"
            lang="en"
            class="bg-warning-subtle text-warning mt-3 rounded-md p-3"
            data-testid="reuse-warning"
          >
            {{ mount.reuse_warning }}
          </p>
        </li>
      </ul>
      <PageNotice
        v-if="compositionModeSaved"
        tone="success"
        class="mt-4"
        data-testid="composition-mode-saved"
      >
        {{
          fill(t.composition_mode_saved, {
            mode: t.composition_modes?.[compositionModeSaved] ?? compositionModeSaved,
          })
        }}
      </PageNotice>
      <form
        v-if="mayChangeComposition"
        class="mt-4 flex flex-wrap items-end gap-3"
        data-testid="composition-mode-form"
        @submit.prevent="saveCompositionMode"
      >
        <LabelledField
          v-slot="{ field }"
          :label="t.composition_mode"
          :help="t.composition_mode_help"
          :error="compositionForm.errors.merge_policy"
          class="min-w-0 flex-[1_1_16rem]"
        >
          <NativeSelect v-bind="field" v-model="compositionForm.merge_policy" name="merge_policy">
            <option v-for="mode in MODES" :key="mode" :value="mode">
              {{ t.composition_modes?.[mode] ?? mode }}
            </option>
          </NativeSelect>
        </LabelledField>
        <Button
          type="submit"
          variant="outline"
          :disabled="compositionForm.processing || compositionForm.merge_policy === compositionMode"
        >
          {{ t.save_composition_mode }}
        </Button>
      </form>
    </PagePanel>

    <PagePanel
      v-if="mayChangeComposition"
      :title="t.fork_builds"
      :intro="t.fork_builds_intro"
      data-testid="fork-builds"
    >
      <PageNotice
        v-if="forkBuildsSaved !== null"
        tone="success"
        class="mb-4"
        data-testid="fork-builds-saved"
      >
        {{ forkBuildsSaved ? t.fork_builds_on : t.fork_builds_off }}
      </PageNotice>
      <form
        class="flex flex-wrap items-center gap-3"
        data-testid="fork-builds-form"
        @submit.prevent="saveForkBuilds"
      >
        <CheckField
          id="fork-builds-enabled"
          v-model="forkForm.fork_builds_enabled"
          name="fork_builds_enabled"
          >{{ t.fork_builds_enabled }}</CheckField
        >
        <Button
          type="submit"
          variant="outline"
          :disabled="forkForm.processing || forkForm.fork_builds_enabled === forkBuilds"
        >
          {{ t.save_fork_builds }}
        </Button>
      </form>
    </PagePanel>

    <PagePanel
      v-if="mayChangeComposition"
      :title="t.anonymous_build_logs"
      :intro="t.anonymous_build_logs_intro"
      data-testid="anonymous-build-logs"
    >
      <PageNotice
        v-if="anonymousBuildLogsSaved !== null"
        tone="success"
        class="mb-4"
        data-testid="anonymous-build-logs-saved"
      >
        {{ anonymousBuildLogsSaved ? t.anonymous_build_logs_on : t.anonymous_build_logs_off }}
      </PageNotice>
      <p
        v-if="project.visibility !== 'public'"
        class="text-muted-foreground mb-3 text-sm"
        data-testid="anonymous-build-logs-not-public"
      >
        {{ t.anonymous_build_logs_not_public }}
      </p>
      <form
        class="flex flex-wrap items-center gap-3"
        data-testid="anonymous-build-logs-form"
        @submit.prevent="saveAnonymousBuildLogs"
      >
        <CheckField
          id="anonymous-build-logs-enabled"
          v-model="logsForm.anonymous_build_logs"
          name="anonymous_build_logs"
          >{{ t.anonymous_build_logs_enabled }}</CheckField
        >
        <Button
          type="submit"
          variant="outline"
          :disabled="logsForm.processing || logsForm.anonymous_build_logs === anonymousBuildLogs"
        >
          {{ t.save_anonymous_build_logs }}
        </Button>
      </form>
    </PagePanel>

    <PagePanel
      v-if="breakGlass"
      :title="t.break_glass"
      :intro="`${fill(t.break_glass_intro, { minutes: breakGlass.window_minutes })} ${fill(
        t.break_glass_used,
        { used: breakGlass.opened_this_hour, max: breakGlass.max_per_hour },
      )}`"
      data-testid="break-glass"
    >
      <ul
        v-if="breakGlass.open.length"
        class="mb-5 flex flex-col gap-2"
        data-testid="break-glass-open"
      >
        <li
          v-for="window in breakGlass.open"
          :key="window.uuid"
          class="border-warning/50 bg-warning-subtle flex flex-wrap items-center justify-between gap-3 rounded-md border p-3 text-sm"
        >
          <span class="min-w-0 break-words">
            {{
              fill(t.break_glass_open_by, {
                who: window.mine ? t.you : window.opened_by,
                until: when(window.expires_at),
                reason: window.reason,
              })
            }}
          </span>
          <Button
            type="button"
            variant="outline"
            size="sm"
            :data-testid="`break-glass-close-${window.uuid}`"
            @click="closeBreakGlass(window.uuid)"
          >
            {{ t.close }}
          </Button>
        </li>
      </ul>

      <form
        class="flex max-w-2xl flex-col gap-1.5"
        data-testid="break-glass-form"
        @submit.prevent="openBreakGlass"
      >
        <label for="break-glass-reason" class="text-sm font-medium">{{ t.reason }}</label>
        <Textarea
          id="break-glass-reason"
          v-model="breakGlassForm.reason"
          rows="3"
          :minlength="breakGlass.min_reason"
          :maxlength="breakGlass.max_reason"
          :aria-invalid="breakGlassForm.errors.reason ? 'true' : undefined"
          aria-describedby="break-glass-reason-help"
          required
        />
        <p id="break-glass-reason-help" class="text-muted-foreground text-sm">
          {{ fill(t.reason_help, { min: breakGlass.min_reason }) }}
        </p>
        <p
          v-if="breakGlassForm.errors.reason"
          :lang="breakGlassForm.errors.refusal ? 'en' : undefined"
          class="text-destructive text-sm"
          role="alert"
          data-testid="break-glass-refusal"
        >
          {{ breakGlassForm.errors.reason }}
          <code v-if="breakGlassForm.errors.refusal" class="font-mono text-xs">{{
            breakGlassForm.errors.refusal
          }}</code>
        </p>
        <div class="mt-2">
          <Button type="submit" variant="destructive" :disabled="breakGlassForm.processing">
            {{ t.open_window }}
          </Button>
        </div>
      </form>
    </PagePanel>
  </PageBody>
</template>
