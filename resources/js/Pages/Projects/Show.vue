<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { router, useForm } from '@inertiajs/vue3'

const props = defineProps({
  organisation: { type: Object, required: true },
  project: { type: Object, required: true },

  // SPEC 8.7.11's composition rows. Each carries `reuse_warning` already
  // decided by App\Composition\CompositionSummary — this template renders
  // it and never recomputes it, so there is one place that knows what
  // `injected` costs.
  composition: { type: Array, default: () => [] },

  // SPEC 8.5.23: the latest builds, a queued one with its queue position and
  // estimated wait, computed by App\Builds\BuildProgress as the API's are.
  builds: { type: Array, default: () => [] },

  // SPEC 8.12.20's break-glass override (RM-239). Null unless the viewer is an
  // installation owner. The page offers the control and shows what is open;
  // App\Access\BreakGlass decides, and a refusal comes back as the form's
  // error with its identifier, so nothing here second-guesses the service.
  breakGlass: { type: Object, default: null },
})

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

function when(iso) {
  return new Date(iso).toLocaleString()
}

function wait(seconds) {
  if (seconds === null || seconds === undefined)
    return 'unknown until a build of this version has finished'
  if (seconds < 60) return 'under a minute'
  const minutes = Math.round(seconds / 60)
  return minutes === 1 ? 'about a minute' : `about ${minutes} minutes`
}
</script>

<template>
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

      🛑 Phase 31 then did the same thing again, and the Analytics page is
      the one where it matters most: SPEC 8.17.1 makes enabling measurement a
      controller obligation under ePrivacy, and the switch for it lived at a
      URL nothing navigated to. An obligation a project administrator cannot
      find is one they cannot discharge — and the same page is where they
      read the k-threshold in force and the retention actually applied.
    -->
    <nav class="mt-6 flex gap-4 text-sm" aria-label="Project settings">
      <a
        class="text-blue-700 underline"
        :href="`/o/${props.organisation.slug}/projects/${props.project.slug}/access`"
        data-testid="access-link"
        >Access</a
      >
      <a
        class="text-blue-700 underline"
        :href="`/o/${props.organisation.slug}/projects/${props.project.slug}/search`"
        data-testid="search-settings-link"
        >Search</a
      >
      <a
        class="text-blue-700 underline"
        :href="`/o/${props.organisation.slug}/projects/${props.project.slug}/policy/simulate`"
        data-testid="policy-simulator-link"
        >Policy simulator</a
      >
      <a
        class="text-blue-700 underline"
        :href="`/o/${props.organisation.slug}/projects/${props.project.slug}/analytics`"
        data-testid="analytics-link"
        >Analytics</a
      >
      <a
        class="text-blue-700 underline"
        :href="`/o/${props.organisation.slug}/projects/${props.project.slug}/theme`"
        data-testid="theme-link"
        >Theme</a
      >
      <a
        class="text-blue-700 underline"
        :href="`/o/${props.organisation.slug}/projects/${props.project.slug}/reader-chrome`"
        data-testid="reader-chrome-link"
        >Reader chrome</a
      >
    </nav>

    <dl class="mt-6 grid grid-cols-2 gap-2 text-sm">
      <dt class="text-gray-500">Visibility</dt>
      <dd>{{ project.visibility }}</dd>
      <dt class="text-gray-500">Inherits organisation roles</dt>
      <dd>{{ project.inherits_organisation_roles ? 'yes' : 'no' }}</dd>
    </dl>

    <section class="mt-10" data-testid="builds">
      <h2 class="text-lg font-semibold">Builds</h2>
      <p v-if="!builds.length" class="mt-2 text-sm text-gray-600">No builds yet.</p>
      <table v-else class="mt-4 w-full text-left text-sm">
        <thead class="text-gray-500">
          <tr>
            <th class="py-1">Version</th>
            <th>State</th>
            <th>Queue</th>
            <th>Started</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="build in builds" :key="build.id" class="border-t border-gray-200">
            <td class="py-1">{{ build.version }}</td>
            <td>{{ build.state }}</td>
            <td :data-testid="`queue-${build.id}`">
              <template v-if="build.queue_position !== null">
                position {{ build.queue_position }}, {{ build.running }} running; starts in
                {{ wait(build.estimated_wait_seconds) }}
              </template>
              <template v-else>-</template>
            </td>
            <td>{{ build.started_at ?? '-' }}</td>
          </tr>
        </tbody>
      </table>
    </section>

    <section v-if="composition.length" class="mt-10">
      <h2 class="text-lg font-semibold">Composition</h2>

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
            <dt class="text-gray-500">Version</dt>
            <dd>{{ mount.language }}/{{ mount.version }}</dd>

            <dt class="text-gray-500">Mounted at</dt>
            <dd>{{ mount.mount_path === '' ? '/ (primary)' : `/${mount.mount_path}` }}</dd>

            <dt class="text-gray-500">Source</dt>
            <dd>{{ mount.source_path === '' ? 'repository root' : mount.source_path }}</dd>

            <!-- SPEC 8.7.7's ceiling, visible beside the mount it governs. -->
            <dt class="text-gray-500">Minimum access</dt>
            <dd>{{ mount.min_access }}</dd>

            <dt class="text-gray-500">Base URL mode</dt>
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
      <h2 class="text-lg font-semibold">Break-glass read access</h2>
      <p class="mt-1 text-sm text-gray-600">
        Reads this project's documentation for {{ breakGlass.window_minutes }} minutes, whatever its
        policy says. Every installation owner is alerted, and the reason is recorded. It needs a
        second factor and a sign-in confirmed in the last five minutes.
        {{ breakGlass.opened_this_hour }} of {{ breakGlass.max_per_hour }} openings used this hour.
      </p>

      <ul v-if="breakGlass.open.length" class="mt-4 space-y-2" data-testid="break-glass-open">
        <li
          v-for="window in breakGlass.open"
          :key="window.uuid"
          class="flex items-start justify-between gap-4 rounded border border-amber-300 bg-amber-50 p-3 text-sm"
        >
          <span>
            Open, by {{ window.mine ? 'you' : window.opened_by }}, until
            {{ when(window.expires_at) }}: {{ window.reason }}
          </span>
          <button
            type="button"
            class="shrink-0 rounded border px-2 py-1"
            :data-testid="`break-glass-close-${window.uuid}`"
            @click="closeBreakGlass(window.uuid)"
          >
            Close
          </button>
        </li>
      </ul>

      <form class="mt-4" data-testid="break-glass-form" @submit.prevent="openBreakGlass">
        <label for="break-glass-reason" class="block text-sm font-medium">Reason</label>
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
          At least {{ breakGlass.min_reason }} characters, in words: what is broken, and why reading
          this project is the way to fix it.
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
          Open a break-glass window
        </button>
      </form>
    </section>
  </main>
</template>
