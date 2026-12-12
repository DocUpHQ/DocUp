<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { computed, reactive } from 'vue'
import { router, usePage } from '@inertiajs/vue3'

// 🛑 SPEC 8.15's per-project reader-chrome settings and SPEC 8.6.5's version order
// (Phase 43, RM-55 D1-03, RM-111 A-12). Every rule is the server's: the
// selector grammar, the vocabularies and the order's slugs are checked by the
// same writer API v3's project update calls, so this page only collects input.
const props = defineProps({
  project: { type: Object, required: true },
  settings: { type: Object, required: true },
  chrome_modes: { type: Array, required: true },
  comparators: { type: Array, required: true },
  version_slugs: { type: Array, default: () => [] },
  status: { type: String, default: null },
})

const page = usePage()
const errors = computed(() => page.props.errors ?? {})

const form = reactive({
  ...props.settings,
  // The editable order starts from the stored one, then every other slug in
  // the order readers see today, so choosing `custom` shows a complete list.
  version_order: [
    ...props.settings.version_order,
    ...props.version_slugs.filter((slug) => !props.settings.version_order.includes(slug)),
  ],
})

function move(index, step) {
  const target = index + step

  if (target < 0 || target >= form.version_order.length) {
    return
  }

  const [slug] = form.version_order.splice(index, 1)
  form.version_order.splice(target, 0, slug)
}

// The page's own path: see the analytics screen for why a page never rebuilds
// its tenant's URL in JavaScript.
function save() {
  router.patch(
    window.location.pathname,
    {
      ...form,
      version_order: form.version_comparator === 'custom' ? form.version_order : [],
    },
    { preserveScroll: true },
  )
}
</script>

<template>
  <main class="mx-auto max-w-4xl p-8">
    <h1 class="text-2xl font-semibold">Reader chrome</h1>
    <p class="mt-2 text-sm text-gray-600">
      What readers of <strong>{{ project.name }}</strong> see around the documentation: the chrome,
      its banners, search, and the order of the version list.
    </p>

    <p
      v-if="status"
      class="mt-4 rounded border border-green-300 bg-green-50 p-3 text-sm text-green-900"
      role="status"
      data-testid="reader-chrome-status"
    >
      {{ status }}
    </p>
    <p
      v-if="errors.settings"
      class="mt-4 rounded border border-red-300 bg-red-50 p-3 text-sm text-red-900"
      role="alert"
      data-testid="reader-chrome-error"
    >
      {{ errors.settings }}
    </p>

    <form class="mt-8 space-y-8" @submit.prevent="save">
      <!-- ───────────────────────────────────────────── SPEC 8.15.7's mode -->
      <fieldset class="space-y-2">
        <legend class="text-lg font-medium">Chrome</legend>
        <label v-for="mode in chrome_modes" :key="mode" class="flex items-start gap-3 text-sm">
          <input v-model="form.chrome_mode" type="radio" :value="mode" class="mt-1" />
          <span>
            <strong>{{ mode }}</strong>
            <span v-if="mode === 'injected'" class="block text-gray-600">
              DocUp's version switcher, search and banners on every page.
            </span>
            <span v-else-if="mode === 'api_only'" class="block text-gray-600">
              Nothing drawn; your theme reads the same data from <code>/_/addons</code>.
            </span>
            <span v-else class="block text-gray-600">
              No chrome and no data. The generator's own search keeps working.
            </span>
          </span>
        </label>
      </fieldset>

      <!-- ─────────────────────────────────────────── SPEC 8.15.6's banners -->
      <fieldset class="space-y-2">
        <legend class="text-lg font-medium">Banners</legend>
        <label class="flex items-center gap-3 text-sm">
          <input v-model="form.notify_old_version" type="checkbox" />
          A reader on an older version than the default is told so
        </label>
        <label class="flex items-center gap-3 text-sm">
          <input v-model="form.notify_development_version" type="checkbox" />
          A reader on a development version is told so
        </label>
        <label class="flex items-center gap-3 text-sm">
          <input v-model="form.notify_pull_request" type="checkbox" />
          A reader on a pull-request preview is told so
        </label>
      </fieldset>

      <!-- ─────────────────────────────────────────── SPEC 8.15.12's takeover -->
      <fieldset class="space-y-2">
        <legend class="text-lg font-medium">Search</legend>
        <label class="flex items-center gap-3 text-sm">
          <input v-model="form.addons_search_takeover" type="checkbox" />
          Replace the generator's own search box with DocUp's search
        </label>
        <label class="block text-sm" for="search-selector">
          <strong>Search box selector</strong>
          <span class="block text-gray-600">
            Type, <code>#id</code>, <code>.class</code> and <code>[attribute]</code> parts only.
            Empty uses the default, <code>input[type='search'], [role='search'] input</code>.
          </span>
        </label>
        <input
          id="search-selector"
          v-model="form.addons_search_selector"
          type="text"
          class="w-full rounded border border-gray-300 p-1 font-mono text-sm"
          spellcheck="false"
        />
      </fieldset>

      <!-- ─────────────────────────────────────── SPEC 8.6.5's version order -->
      <fieldset class="space-y-2">
        <legend class="text-lg font-medium">Version order</legend>
        <p class="text-sm text-gray-600">
          The same order decides the version list and which version is <code>stable</code>.
        </p>
        <label class="block text-sm" for="comparator">
          <strong>Order by</strong>
        </label>
        <select
          id="comparator"
          v-model="form.version_comparator"
          class="rounded border border-gray-300 p-1 text-sm"
        >
          <option v-for="comparator in comparators" :key="comparator" :value="comparator">
            {{ comparator }}
          </option>
        </select>
        <label class="flex items-center gap-3 text-sm">
          <input v-model="form.pin_channels_to_top" type="checkbox" />
          Pin <code>latest</code> and <code>stable</code> to the top of the list
        </label>

        <ol
          v-if="form.version_comparator === 'custom'"
          class="mt-2 space-y-1 text-sm"
          data-testid="version-order"
        >
          <li
            v-for="(slug, index) in form.version_order"
            :key="slug"
            class="flex items-center gap-2"
          >
            <span class="w-8 text-right text-gray-500">{{ index + 1 }}.</span>
            <code class="flex-1">{{ slug }}</code>
            <button
              type="button"
              class="rounded border px-2"
              :aria-label="`Move ${slug} up`"
              @click="move(index, -1)"
            >
              ↑
            </button>
            <button
              type="button"
              class="rounded border px-2"
              :aria-label="`Move ${slug} down`"
              @click="move(index, 1)"
            >
              ↓
            </button>
          </li>
        </ol>
      </fieldset>

      <button
        type="submit"
        class="rounded bg-gray-900 px-3 py-1.5 text-sm font-medium text-white"
        data-testid="save-reader-chrome"
      >
        Save
      </button>
    </form>
  </main>
</template>
