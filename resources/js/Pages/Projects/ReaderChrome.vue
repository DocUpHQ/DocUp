<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { computed, reactive } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import { ArrowDown, ArrowUp } from '@lucide/vue'
import CheckField from '@/Components/CheckField.vue'
import CodedText from '@/Components/CodedText.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import { Button } from '@/Components/ui/button'
import { Input } from '@/Components/ui/input'
import { NativeSelect } from '@/Components/ui/native-select'
import { RadioGroup, RadioGroupItem } from '@/Components/ui/radio-group'
import { fill } from '@/messages.js'

// 🛑 SPEC 8.15's per-project reader-chrome settings and SPEC 8.6.5's version order
// (RM-55 D1-03, RM-111 A-12). Every rule is the server's: the
// selector grammar, the vocabularies and the order's slugs are checked by the
// same writer API v3's project update calls, so this page only collects input.
const props = defineProps({
  project: { type: Object, required: true },
  nav: { type: Object, required: true },
  settings: { type: Object, required: true },
  chrome_modes: { type: Array, required: true },
  comparators: { type: Array, required: true },
  version_slugs: { type: Array, default: () => [] },
  status: { type: String, default: null },

  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

// What each chrome mode does, by the mode's own identifier.
const MODE_HELP = { injected: 'mode_injected', api_only: 'mode_api_only', off: 'mode_off' }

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
  <Head :title="`${t.title} — ${project.name}`" />

  <ProjectFrame :nav="nav" />

  <PageBody>
    <PageHeader :title="t.title" :intro="`${t.intro_before} ${project.name} ${t.intro_after}`" />

    <PageNotice v-if="status" tone="success" data-testid="reader-chrome-status">{{
      status
    }}</PageNotice>
    <PageNotice
      v-if="errors.settings"
      lang="en"
      tone="danger"
      role="alert"
      data-testid="reader-chrome-error"
    >
      {{ errors.settings }}
    </PageNotice>

    <form class="flex flex-col gap-6" @submit.prevent="save">
      <div class="grid items-start gap-6 lg:grid-cols-2">
        <!-- ───────────────────────────────────────────── SPEC 8.15.7's mode -->
        <PagePanel :title="t.chrome">
          <RadioGroup v-model="form.chrome_mode" :aria-label="t.chrome" class="gap-4">
            <div v-for="mode in chrome_modes" :key="mode" class="flex items-start gap-3">
              <RadioGroupItem
                :id="`chrome-mode-${mode}`"
                :value="mode"
                :aria-describedby="`chrome-mode-${mode}-help`"
              />
              <div class="min-w-0 pt-px text-sm">
                <label :for="`chrome-mode-${mode}`" class="font-mono font-semibold">{{
                  mode
                }}</label>
                <p
                  :id="`chrome-mode-${mode}-help`"
                  class="text-muted-foreground [&_code]:font-mono"
                >
                  <CodedText :text="t[MODE_HELP[mode] ?? 'mode_off']" />
                </p>
              </div>
            </div>
          </RadioGroup>
        </PagePanel>

        <!-- ─────────────────────────────────────────── SPEC 8.15.6's banners -->
        <PagePanel :title="t.banners">
          <div class="flex flex-col gap-4">
            <CheckField v-model="form.notify_old_version">{{ t.notify_old }}</CheckField>
            <CheckField v-model="form.notify_development_version">
              {{ t.notify_development }}
            </CheckField>
            <CheckField v-model="form.notify_pull_request">{{ t.notify_pull_request }}</CheckField>
          </div>
        </PagePanel>

        <!-- ─────────────────────────────────────────── SPEC 8.15.12's takeover -->
        <PagePanel :title="t.search">
          <div class="flex flex-col gap-4">
            <CheckField v-model="form.addons_search_takeover">{{ t.search_takeover }}</CheckField>
            <LabelledField
              id="search-selector"
              v-slot="{ id }"
              :label="t.search_selector"
              :error="errors.addons_search_selector"
            >
              <Input
                :id="id"
                v-model="form.addons_search_selector"
                type="text"
                class="font-mono"
                spellcheck="false"
                maxlength="200"
                :aria-invalid="errors.addons_search_selector ? 'true' : undefined"
                :aria-describedby="
                  [
                    'search-selector-help',
                    errors.addons_search_selector ? 'search-selector-error' : null,
                  ]
                    .filter(Boolean)
                    .join(' ')
                "
              />
              <p id="search-selector-help" class="text-muted-foreground text-sm [&_code]:font-mono">
                <CodedText :text="t.search_selector_help" />
              </p>
            </LabelledField>
          </div>
        </PagePanel>

        <!-- ─────────────────────────────────────── SPEC 8.6.5's version order -->
        <PagePanel :title="t.version_order">
          <div class="flex flex-col gap-4">
            <p class="text-muted-foreground text-sm [&_code]:font-mono">
              <CodedText :text="t.version_order_intro" />
            </p>
            <LabelledField id="comparator" v-slot="{ id }" :label="t.order_by" class="max-w-xs">
              <NativeSelect :id="id" v-model="form.version_comparator">
                <option v-for="comparator in comparators" :key="comparator" :value="comparator">
                  {{ comparator }}
                </option>
              </NativeSelect>
            </LabelledField>
            <CheckField v-model="form.pin_channels_to_top">
              <CodedText :text="t.pin_channels" />
            </CheckField>

            <ol
              v-if="form.version_comparator === 'custom'"
              class="divide-y rounded-md border text-sm"
              data-testid="version-order"
            >
              <li
                v-for="(slug, index) in form.version_order"
                :key="slug"
                class="flex items-center gap-3 px-3 py-1.5"
              >
                <span class="text-muted-foreground w-6 text-right tabular-nums">{{
                  index + 1
                }}</span>
                <code class="min-w-0 flex-1 font-mono break-all">{{ slug }}</code>
                <Button
                  type="button"
                  variant="outline"
                  size="icon-sm"
                  :aria-label="fill(t.move_up, { slug })"
                  :disabled="index === 0"
                  @click="move(index, -1)"
                >
                  <ArrowUp aria-hidden="true" />
                </Button>
                <Button
                  type="button"
                  variant="outline"
                  size="icon-sm"
                  :aria-label="fill(t.move_down, { slug })"
                  :disabled="index === form.version_order.length - 1"
                  @click="move(index, 1)"
                >
                  <ArrowDown aria-hidden="true" />
                </Button>
              </li>
            </ol>
          </div>
        </PagePanel>
      </div>

      <div class="flex justify-end">
        <Button type="submit" data-testid="save-reader-chrome">{{ t.save }}</Button>
      </div>
    </form>
  </PageBody>
</template>
