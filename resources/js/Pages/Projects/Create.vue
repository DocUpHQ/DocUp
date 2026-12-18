<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  Creating a project (§17 P48, D2; RM-319).

  The form collects; `App\Projects\Projects::create()` decides. The short
  name's rules, the quota and the address are the server's, and a refusal
  comes back on the short-name field in words.

  🛑 The two choices that cannot be changed afterwards, the short name and
  how a page's address is built, each say so beside the control (WCAG 3.3.2),
  and the page shows the address the short name will make before the project
  exists (WCAG 3.3.4: a mistake is seen before it is committed).
-->
<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import { Globe, Lock, UserRound, Users } from '@lucide/vue'
import { computed } from 'vue'
import FormField from '@/Components/FormField.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import {
  Breadcrumb,
  BreadcrumbItem,
  BreadcrumbLink,
  BreadcrumbList,
  BreadcrumbPage,
  BreadcrumbSeparator,
} from '@/Components/ui/breadcrumb'
import { Button } from '@/Components/ui/button'
import { RadioGroup, RadioGroupItem } from '@/Components/ui/radio-group'
import { Textarea } from '@/Components/ui/textarea'

const props = defineProps({
  organisation: { type: Object, required: true },
  apex: { type: String, default: null },
  levels: { type: Array, required: true },
  schemes: { type: Array, required: true },
  defaults: { type: Object, required: true },
  forced_public: { type: Boolean, default: false },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

/* An icon for each visibility level, beside its name and never instead of it. */
const LEVEL_ICONS = { public: Globe, authenticated: UserRound, members: Users, restricted: Lock }

const projectsHref = computed(() => `/o/${props.organisation.slug}/projects`)

const form = useForm({
  name: '',
  slug: '',
  description: '',
  visibility: props.defaults.visibility,
  versioning_scheme: props.defaults.versioning_scheme,
})

// What the short name will make, as it is typed, with a gap where the name
// goes until there is one. Shown as text, never built into a link: the
// project does not exist yet.
const address = computed(() =>
  props.apex ? `https://${form.slug.trim() === '' ? '…' : form.slug.trim()}.${props.apex}/` : null,
)

function submit() {
  form.post(projectsHref.value)
}
</script>

<template>
  <Head :title="t.title" />
  <PageBody width="narrow">
    <Breadcrumb :label="t.trail_label">
      <BreadcrumbList>
        <BreadcrumbItem>
          <BreadcrumbLink as-child>
            <Link :href="projectsHref">{{ t.trail_projects }}</Link>
          </BreadcrumbLink>
        </BreadcrumbItem>
        <BreadcrumbSeparator />
        <BreadcrumbItem>
          <BreadcrumbPage>{{ t.title }}</BreadcrumbPage>
        </BreadcrumbItem>
      </BreadcrumbList>
    </Breadcrumb>

    <PageHeader :title="t.title" :intro="t.intro" />

    <form class="flex flex-col gap-6" data-testid="create-project" @submit.prevent="submit">
      <PagePanel :title="t.details">
        <div class="flex flex-col gap-5">
          <FormField
            v-model="form.name"
            name="name"
            :label="t.name"
            :help="t.name_help"
            :error="form.errors.name"
            required
            maxlength="255"
            autocomplete="off"
          />
          <FormField
            v-model="form.slug"
            name="slug"
            :label="t.slug"
            :help="t.slug_help"
            :error="form.errors.slug"
            required
            maxlength="64"
            autocomplete="off"
            autocapitalize="none"
            spellcheck="false"
            class="[&_input]:font-mono"
          />
          <p class="text-sm" data-testid="address" aria-live="polite">
            <template v-if="address">
              <span class="text-muted-foreground">{{ t.address_will_be }}</span>
              {{ ' ' }}
              <code class="font-mono font-semibold break-all">{{ address }}</code>
            </template>
            <span v-else class="text-muted-foreground">{{ t.address_none }}</span>
          </p>
          <LabelledField
            id="description"
            v-slot="{ field }"
            :label="t.description"
            :error="form.errors.description"
          >
            <Textarea
              v-bind="field"
              v-model="form.description"
              name="description"
              rows="3"
              maxlength="2000"
            />
          </LabelledField>
        </div>
      </PagePanel>

      <PagePanel :title="t.reading" :intro="t.visibility_help">
        <PageNotice v-if="forced_public" tone="warning" role="note" class="mb-4">
          {{ t.forced_public }}
        </PageNotice>
        <RadioGroup v-model="form.visibility" :aria-label="t.visibility" class="gap-4">
          <div v-for="level in levels" :key="level" class="flex items-start gap-3">
            <RadioGroupItem
              :id="`visibility-${level}`"
              :value="level"
              :aria-describedby="`visibility-${level}-help`"
            />
            <div class="min-w-0 pt-px text-sm">
              <label :for="`visibility-${level}`" class="flex items-center gap-2 font-semibold">
                <component
                  :is="LEVEL_ICONS[level] ?? Lock"
                  class="text-muted-foreground size-4"
                  aria-hidden="true"
                />
                {{ t.level_names?.[level] ?? level }}
              </label>
              <p :id="`visibility-${level}-help`" class="text-muted-foreground">
                {{ t.level_help?.[level] }}
              </p>
            </div>
          </div>
        </RadioGroup>
        <p v-if="form.errors.visibility" role="alert" class="text-destructive mt-3 text-sm">
          {{ form.errors.visibility }}
        </p>
      </PagePanel>

      <PagePanel :title="t.layout" :intro="t.scheme_help">
        <RadioGroup v-model="form.versioning_scheme" :aria-label="t.scheme" class="gap-4">
          <div v-for="scheme in schemes" :key="scheme" class="flex items-center gap-3">
            <RadioGroupItem :id="`scheme-${scheme}`" :value="scheme" />
            <label :for="`scheme-${scheme}`" class="text-sm font-medium">
              {{ t.schemes?.[scheme] ?? scheme }}
            </label>
          </div>
        </RadioGroup>
        <p v-if="form.errors.versioning_scheme" role="alert" class="text-destructive mt-3 text-sm">
          {{ form.errors.versioning_scheme }}
        </p>
      </PagePanel>

      <div class="flex flex-wrap gap-3">
        <Button type="submit" :disabled="form.processing" data-testid="submit">
          {{ t.submit }}
        </Button>
        <Button as-child variant="outline">
          <Link :href="projectsHref">{{ t.cancel }}</Link>
        </Button>
      </div>
    </form>
  </PageBody>
</template>
