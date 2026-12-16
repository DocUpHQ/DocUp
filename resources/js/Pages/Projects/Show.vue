<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { Head, router, useForm } from '@inertiajs/vue3'
import { fill } from '../../messages.js'
import ScrollTable from '../../Components/ScrollTable.vue'

const props = defineProps({
  organisation: { type: Object, required: true },
  project: { type: Object, required: true },

  // SPEC 8.7.11's composition rows. Each carries `reuse_warning` already
  // decided by App\Composition\CompositionSummary — this template renders
  // it and never recomputes it, so there is one place that knows what
  // `injected` costs.
  composition: { type: Array, default: () => [] },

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

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

const openForm = useForm({ min_access: '' })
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
  if (seconds === null || seconds === undefined) return props.t.wait_unknown
  if (seconds < 60) return props.t.wait_under_minute
  const minutes = Math.round(seconds / 60)
  return minutes === 1 ? props.t.wait_one_minute : fill(props.t.wait_minutes, { minutes })
}
</script>

<template>
  <Head :title="project.name" />

  <main class="mx-auto max-w-3xl p-8">
    <h1 class="text-2xl font-semibold">{{ project.name }}</h1>
    <p v-if="project.description" class="mt-2 text-gray-600">{{ project.description }}</p>

    <!--
      🛑 The project's own sub-pages, which had nothing linking to them.

      SPEC 8.12.25 requires the policy simulator to exist "in the UI" and SPEC
      8.16.2 requires the search engine's limits to be stated "in the product
      UI, not only the documentation". Both were pages at URLs nothing
      navigated to, which satisfies the letter and misses the point: the person
      who fields "why can't I find `go`?" is not the person with the path.

      🛑 The Analytics page is the one where it matters most: SPEC 8.17.1
      makes enabling measurement a controller obligation under ePrivacy, and
      the switch for it is on that page. An obligation a project administrator cannot
      find is one they cannot discharge — and the same page is where they
      read the k-threshold in force and the retention actually applied.
    -->
    <nav class="mt-6 flex flex-wrap gap-x-4 gap-y-2 text-sm" :aria-label="t.nav_label">
      <a
        class="text-blue-700 underline"
        :href="`/o/${props.organisation.slug}/projects/${props.project.slug}/access`"
        data-testid="access-link"
        >{{ t.nav_access }}</a
      >
      <a
        class="text-blue-700 underline"
        :href="`/o/${props.organisation.slug}/projects/${props.project.slug}/search`"
        data-testid="search-settings-link"
        >{{ t.nav_search }}</a
      >
      <a
        class="text-blue-700 underline"
        :href="`/o/${props.organisation.slug}/projects/${props.project.slug}/policy/simulate`"
        data-testid="policy-simulator-link"
        >{{ t.nav_policy_simulator }}</a
      >
      <a
        class="text-blue-700 underline"
        :href="`/o/${props.organisation.slug}/projects/${props.project.slug}/analytics`"
        data-testid="analytics-link"
        >{{ t.nav_analytics }}</a
      >
      <a
        class="text-blue-700 underline"
        :href="`/o/${props.organisation.slug}/projects/${props.project.slug}/theme`"
        data-testid="theme-link"
        >{{ t.nav_theme }}</a
      >
      <a
        class="text-blue-700 underline"
        :href="`/o/${props.organisation.slug}/projects/${props.project.slug}/reader-chrome`"
        data-testid="reader-chrome-link"
        >{{ t.nav_reader_chrome }}</a
      >
    </nav>

    <dl class="mt-6 grid grid-cols-2 gap-2 text-sm">
      <dt class="text-gray-500">{{ t.visibility }}</dt>
      <dd>{{ project.visibility }}</dd>
      <dt class="text-gray-500">{{ t.inherits_roles }}</dt>
      <dd>{{ project.inherits_organisation_roles ? t.yes : t.no }}</dd>
    </dl>

    <p
      v-if="opened"
      class="mt-6 rounded border border-green-300 bg-green-50 p-3 text-sm text-green-900"
      role="status"
      data-testid="component-opened"
    >
      {{ fill(t.locked_opened, { name: opened.name }) }}
      <template v-if="opened.versions.length">
        {{ fill(t.locked_taken_down, { versions: opened.versions.join(', ') }) }}
      </template>
    </p>

    <section
      v-if="locked.length"
      class="mt-6 rounded border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900"
      aria-labelledby="locked-title"
      data-testid="locked-components"
    >
      <h2 id="locked-title" class="text-lg font-semibold">{{ t.locked }}</h2>
      <p class="mt-1">{{ t.locked_intro }}</p>
      <p v-if="openForm.errors.min_access" class="mt-2 text-red-800" role="alert">
        {{ openForm.errors.min_access }}
      </p>

      <ul class="mt-3 space-y-3">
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
            <button
              type="button"
              class="mt-2 rounded border border-amber-700 px-2 py-1"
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
            </button>
          </template>
          <p v-else class="mt-1">{{ t.locked_ask }}</p>
        </li>
      </ul>
    </section>

    <section class="mt-10" data-testid="builds">
      <h2 class="text-lg font-semibold">{{ t.builds }}</h2>
      <p v-if="!builds.length" class="mt-2 text-sm text-gray-600">{{ t.no_builds }}</p>
      <ScrollTable v-else :label="t.builds">
        <table class="mt-4 w-full text-left text-sm">
          <thead class="text-gray-500">
            <tr>
              <th scope="col" class="py-1">{{ t.col_version }}</th>
              <th scope="col">{{ t.col_state }}</th>
              <th scope="col">{{ t.col_queue }}</th>
              <th scope="col">{{ t.col_started }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="build in builds" :key="build.id" class="border-t border-gray-200">
              <td class="py-1">{{ build.version }}</td>
              <td>{{ build.state }}</td>
              <td :data-testid="`queue-${build.id}`">
                <template v-if="build.queue_position !== null">
                  {{
                    fill(t.queue_position, {
                      position: build.queue_position,
                      running: build.running,
                      wait: wait(build.estimated_wait_seconds),
                    })
                  }}
                </template>
                <template v-else>-</template>
              </td>
              <td>{{ build.started_at ?? '-' }}</td>
            </tr>
          </tbody>
        </table>
      </ScrollTable>
    </section>

    <section v-if="composition.length" class="mt-10">
      <h2 class="text-lg font-semibold">{{ t.composition }}</h2>

      <ul class="mt-4 space-y-4">
        <li
          v-for="mount in composition"
          :key="`${mount.version}-${mount.component}`"
          class="rounded border border-gray-200 p-4 text-sm"
        >
          <div class="flex items-baseline justify-between gap-4">
            <span class="font-medium">{{ mount.component_name }}</span>
            <code class="text-xs text-gray-500">{{ mount.component }}</code>
          </div>

          <dl class="mt-3 grid grid-cols-2 gap-1 text-xs">
            <dt class="text-gray-500">{{ t.mount_version }}</dt>
            <dd>{{ mount.language }}/{{ mount.version }}</dd>

            <dt class="text-gray-500">{{ t.mounted_at }}</dt>
            <dd>{{ mount.mount_path === '' ? t.primary : `/${mount.mount_path}` }}</dd>

            <dt class="text-gray-500">{{ t.source }}</dt>
            <dd>{{ mount.source_path === '' ? t.repository_root : mount.source_path }}</dd>

            <!-- SPEC 8.7.7's ceiling, visible beside the mount it governs. -->
            <dt class="text-gray-500">{{ t.min_access }}</dt>
            <dd>{{ mount.min_access }}</dd>

            <dt class="text-gray-500">{{ t.base_url_mode }}</dt>
            <dd>{{ mount.base_url_mode }}</dd>
          </dl>

          <!--
            🛑 SPEC 8.7.11's required warning. Rendered from the server's
            own `reuse_warning`, so the condition and the wording live in
            one place and a layout tidy-up cannot quietly delete the rule.
          -->
          <p
            v-if="mount.reuse_warning"
            class="mt-3 rounded bg-amber-50 p-3 text-xs text-amber-900"
            data-testid="reuse-warning"
          >
            {{ mount.reuse_warning }}
          </p>
        </li>
      </ul>
    </section>

    <section v-if="breakGlass" class="mt-10" data-testid="break-glass">
      <h2 class="text-lg font-semibold">{{ t.break_glass }}</h2>
      <p class="mt-1 text-sm text-gray-600">
        {{ fill(t.break_glass_intro, { minutes: breakGlass.window_minutes }) }}
        {{
          fill(t.break_glass_used, {
            used: breakGlass.opened_this_hour,
            max: breakGlass.max_per_hour,
          })
        }}
      </p>

      <ul v-if="breakGlass.open.length" class="mt-4 space-y-2" data-testid="break-glass-open">
        <li
          v-for="window in breakGlass.open"
          :key="window.uuid"
          class="flex items-start justify-between gap-4 rounded border border-amber-300 bg-amber-50 p-3 text-sm"
        >
          <span>
            {{
              fill(t.break_glass_open_by, {
                who: window.mine ? t.you : window.opened_by,
                until: when(window.expires_at),
                reason: window.reason,
              })
            }}
          </span>
          <button
            type="button"
            class="shrink-0 rounded border px-2 py-1"
            :data-testid="`break-glass-close-${window.uuid}`"
            @click="closeBreakGlass(window.uuid)"
          >
            {{ t.close }}
          </button>
        </li>
      </ul>

      <form class="mt-4" data-testid="break-glass-form" @submit.prevent="openBreakGlass">
        <label for="break-glass-reason" class="block text-sm font-medium">{{ t.reason }}</label>
        <textarea
          id="break-glass-reason"
          v-model="breakGlassForm.reason"
          class="mt-1 w-full rounded border p-2 text-sm"
          rows="3"
          :minlength="breakGlass.min_reason"
          :maxlength="breakGlass.max_reason"
          :aria-invalid="breakGlassForm.errors.reason ? 'true' : undefined"
          aria-describedby="break-glass-reason-help"
          required
        />
        <p id="break-glass-reason-help" class="mt-1 text-xs text-gray-500">
          {{ fill(t.reason_help, { min: breakGlass.min_reason }) }}
        </p>
        <p
          v-if="breakGlassForm.errors.reason"
          class="mt-2 text-sm text-red-700"
          role="alert"
          data-testid="break-glass-refusal"
        >
          {{ breakGlassForm.errors.reason }}
          <code v-if="breakGlassForm.errors.refusal" class="text-xs">{{
            breakGlassForm.errors.refusal
          }}</code>
        </p>
        <button
          type="submit"
          class="mt-3 rounded bg-red-700 px-3 py-2 text-sm text-white disabled:opacity-50"
          :disabled="breakGlassForm.processing"
        >
          {{ t.open_window }}
        </button>
      </form>
    </section>
  </main>
</template>
