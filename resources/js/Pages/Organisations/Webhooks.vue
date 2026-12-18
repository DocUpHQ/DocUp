<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The organisation's outgoing webhooks (§8.19.4; §17 P48 D3, RM-320).

  - Each endpoint with what it sends, its state in colour, icon and word,
    and when it last sent.
  - 🛑 A reader sees an endpoint's host, never its whole address: a Slack or
    Teams hook address is itself the credential (the server decides this).
  - A manager adds one here; its signing secret is shown once, on its own
    page, straight afterwards.
-->
<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3'
import FormField from '@/Components/FormField.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { Button } from '@/Components/ui/button'
import { Checkbox } from '@/Components/ui/checkbox'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  endpoints: { type: Array, required: true },
  events: { type: Array, required: true },
  shapes: { type: Array, required: true },
  projects: { type: Array, required: true },
  may: { type: Object, required: true },
  status: { type: String, default: null },
  // Inertia's shared validation errors; `webhook` is a refusal from the server.
  errors: { type: Object, default: () => ({}) },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})

/** An endpoint's state as a tone; the word and icon come with it. */
const TONES = { active: 'success', disabled: 'neutral', auto_disabled: 'danger' }

const name = (endpoint) => endpoint.label || endpoint.url

const form = useForm({ url: '', label: '', shape: 'docup', project: '', events: [] })

function choose(value, on) {
  form.events = on
    ? [...new Set([...form.events, value])]
    : form.events.filter((event) => event !== value)
}

function create() {
  form.post(`/o/${props.organisation.slug}/webhooks`, { preserveScroll: true })
}
</script>

<template>
  <Head :title="t.title" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro" />

    <PageNotice v-if="status" tone="success" data-testid="webhooks-status">
      {{ t.status?.[status] ?? status }}
    </PageNotice>
    <PageNotice v-if="errors.webhook" tone="danger" role="alert" data-testid="webhooks-refusal">
      {{ errors.webhook }}
    </PageNotice>
    <PageNotice v-if="!may.manage" role="note">{{ t.no_manage }}</PageNotice>

    <PagePanel :title="t.list" flush>
      <p v-if="endpoints.length === 0" class="text-muted-foreground p-5">{{ t.empty }}</p>
      <Table v-else :label="t.list" class="min-w-[48rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[34%]">{{ t.col_endpoint }}</th>
            <th scope="col" class="w-[30%]">{{ t.col_events }}</th>
            <th scope="col" class="w-[14%]">{{ t.col_state }}</th>
            <th scope="col" class="w-[14%]">{{ t.col_last }}</th>
            <th scope="col" class="w-[8%] text-right">
              <span class="sr-only">{{ t.open }}</span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="endpoint in endpoints" :key="endpoint.id" :data-endpoint="endpoint.id">
            <th scope="row">
              <span class="block font-semibold break-all">{{ name(endpoint) }}</span>
              <span
                v-if="endpoint.label"
                class="text-muted-foreground block text-sm font-normal break-all"
              >
                {{ endpoint.url }}
              </span>
              <span class="text-muted-foreground block text-sm font-normal">
                {{
                  endpoint.project === null ? t.all_projects : endpoint.project || t.project_hidden
                }}
              </span>
            </th>
            <td>
              <ul class="flex flex-col gap-1 text-sm">
                <li v-for="event in endpoint.events" :key="event">{{ event }}</li>
              </ul>
            </td>
            <td>
              <StatusBadge :tone="TONES[endpoint.state] ?? 'neutral'">
                {{ t.states?.[endpoint.state] ?? endpoint.state }}
              </StatusBadge>
            </td>
            <td>{{ endpoint.last_delivery_at ?? t.never }}</td>
            <td class="text-right">
              <Button as-child variant="outline" size="sm">
                <Link
                  :href="`/o/${organisation.slug}/webhooks/${endpoint.id}`"
                  :aria-label="fill(t.open_named, { name: name(endpoint) })"
                >
                  {{ t.open }}
                </Link>
              </Button>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>

    <PagePanel v-if="may.manage" :title="t.create" :intro="t.create_intro">
      <form class="flex flex-col gap-4" data-testid="webhook-form" @submit.prevent="create">
        <FormField
          v-model="form.url"
          name="url"
          type="url"
          :label="t.url"
          :help="t.url_help"
          :error="form.errors.url"
          class="max-w-2xl"
          required
          maxlength="2048"
          autocomplete="off"
          inputmode="url"
        />
        <FormField
          v-model="form.label"
          name="label"
          :label="t.label"
          :help="t.label_help"
          :error="form.errors.label"
          class="max-w-xl"
          maxlength="191"
        />
        <div class="grid max-w-2xl gap-4 md:grid-cols-2">
          <LabelledField
            id="webhook-shape"
            v-slot="{ field }"
            :label="t.shape"
            :error="form.errors.shape"
          >
            <NativeSelect v-bind="field" v-model="form.shape" name="shape" required>
              <option v-for="shape in shapes" :key="shape" :value="shape">
                {{ t.shapes?.[shape] ?? shape }}
              </option>
            </NativeSelect>
          </LabelledField>
          <LabelledField
            id="webhook-project"
            v-slot="{ field }"
            :label="t.project"
            :help="t.project_help"
            :error="form.errors.project"
          >
            <NativeSelect v-bind="field" v-model="form.project" name="project">
              <option value="">{{ t.all_projects }}</option>
              <option v-for="project in projects" :key="project.id" :value="project.id">
                {{ project.name }}
              </option>
            </NativeSelect>
          </LabelledField>
        </div>

        <fieldset class="flex flex-col gap-1">
          <legend class="text-sm font-medium">{{ t.events_legend }}</legend>
          <!-- The whole row is the target, so the box meets the 44px minimum. -->
          <div class="grid gap-x-6 gap-y-1 md:grid-cols-2">
            <label
              v-for="event in events"
              :key="event.value"
              :for="`event-${event.value}`"
              class="hover:bg-muted flex min-h-11 cursor-pointer items-center gap-3 rounded-md px-2 py-2"
            >
              <Checkbox
                :id="`event-${event.value}`"
                :model-value="form.events.includes(event.value)"
                :data-event="event.value"
                @update:model-value="choose(event.value, $event)"
              />
              <span class="text-sm">{{ event.label }}</span>
            </label>
          </div>
          <p v-if="form.errors.events" class="text-destructive text-sm" role="alert">
            {{ form.errors.events }}
          </p>
        </fieldset>

        <div>
          <Button type="submit" :disabled="form.processing" data-webhook-create>
            {{ t.create_submit }}
          </Button>
        </div>
      </form>
    </PagePanel>
  </PageBody>
</template>
