<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  A person's own API tokens in one organisation (§8.13.6, §17 P48 D3; RM-320).

  - 🛑 **The secret is shown once.** The server flashes it for the one page view
    that follows creating or replacing a token, and keeps only its hash. It is
    shown in full, never cut, and can be copied with one press.
  - The choices are the things this person may do here, and nothing else: a
    token cannot do more than its holder, and the server refuses it in the same
    words if a request tries (§8.13.6).
  - 🛑 **Revoking and replacing ask first, by name** (WCAG 3.3.4): a revoked
    token stops working at once, and that cannot be undone.
-->
<script setup>
import { Head, router, useForm } from '@inertiajs/vue3'
import { CircleCheck, CircleX, Clock, Copy, RefreshCw } from '@lucide/vue'
import { computed, ref } from 'vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import FormField from '@/Components/FormField.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { Button } from '@/Components/ui/button'
import { Checkbox } from '@/Components/ui/checkbox'
import { Input } from '@/Components/ui/input'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  tokens: { type: Array, required: true },
  capabilities: { type: Array, required: true },
  projects: { type: Array, required: true },
  latest: { type: String, required: true },
  may: { type: Object, required: true },
  issued: { type: Object, default: null },
  status: { type: String, default: null },
  // Inertia's shared validation errors; `token` is a refusal from the server.
  errors: { type: Object, default: () => ({}) },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})

/* A token's state as a tone and an icon, beside its name and never instead of it. */
const STATES = {
  active: { tone: 'success', icon: CircleCheck },
  rotated: { tone: 'warning', icon: Clock },
  expired: { tone: 'neutral', icon: Clock },
  revoked: { tone: 'danger', icon: CircleX },
}

const base = computed(() => `/o/${props.organisation.slug}/tokens`)

const form = useForm({
  name: '',
  capabilities: [],
  project: '',
  expires_on: '',
  cidr_allowlist: '',
})

function choose(id, on) {
  form.capabilities = on
    ? [...new Set([...form.capabilities, id])]
    : form.capabilities.filter((c) => c !== id)
}

function create() {
  form.post(base.value, { preserveScroll: true, onSuccess: () => form.reset() })
}

function rotate(token) {
  router.post(`${base.value}/${token.id}/rotate`, {}, { preserveScroll: true })
}

function revoke(token) {
  router.delete(`${base.value}/${token.id}`, { preserveScroll: true })
}

// Said in a live region, so a screen reader hears that the copy worked.
const copied = ref(false)

async function copy() {
  await navigator.clipboard?.writeText(props.issued.secret)
  copied.value = true
}

const day = (iso) => (iso ? new Date(iso).toLocaleDateString() : props.t.never)

/*
 * An expiry is a calendar day the person chose, stored as its last second in
 * UTC. Read in local time it was the next day for anyone east of UTC, so a
 * token shown as good for 1 July had stopped early that morning (RM-785,
 * B39-8). It is the chosen day in UTC, which is the day the server means.
 */
const expiryDay = (iso) =>
  iso ? new Date(iso).toLocaleDateString(undefined, { timeZone: 'UTC' }) : props.t.never
</script>

<template>
  <Head :title="t.title" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro" />

    <PageNotice v-if="status" tone="success" data-testid="tokens-status">{{ status }}</PageNotice>
    <PageNotice
      v-if="errors.token && !form.errors.token"
      tone="danger"
      role="alert"
      data-testid="tokens-refusal"
    >
      {{ errors.token }}
    </PageNotice>

    <PageNotice
      v-if="issued"
      tone="warning"
      :title="fill(t.copy_now, { name: issued.name })"
      data-testid="issued-token"
    >
      <span class="flex flex-wrap items-center gap-3">
        <code class="text-foreground font-mono break-all">{{ issued.secret }}</code>
        <Button type="button" variant="outline" size="sm" data-token-copy @click="copy">
          <Copy aria-hidden="true" />
          {{ t.copy }}
        </Button>
        <span role="status">{{ copied ? t.copied : '' }}</span>
      </span>
    </PageNotice>

    <PagePanel :title="t.list" flush>
      <p v-if="tokens.length === 0" class="text-muted-foreground p-5">{{ t.empty }}</p>

      <Table v-else :label="t.list" class="min-w-[52rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[20%]">{{ t.col_name }}</th>
            <th scope="col" class="w-[16%]">{{ t.col_reach }}</th>
            <th scope="col" class="w-[22%]">{{ t.col_capabilities }}</th>
            <th scope="col" class="w-[12%]">{{ t.col_state }}</th>
            <th scope="col" class="w-[10%]">{{ t.col_expires }}</th>
            <th scope="col" class="w-[10%]">{{ t.col_last_used }}</th>
            <th scope="col" class="w-[10%] text-right">{{ t.col_actions }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="token in tokens" :key="token.id" :data-token="token.name">
            <th scope="row">{{ token.name }}</th>
            <td>{{ token.project ?? t.everywhere }}</td>
            <td>
              <ul class="flex flex-col gap-1">
                <li v-for="capability in token.capabilities" :key="capability">
                  <code class="font-mono text-sm break-all">{{ capability }}</code>
                </li>
              </ul>
            </td>
            <td>
              <StatusBadge
                :tone="STATES[token.state]?.tone ?? 'neutral'"
                :icon="STATES[token.state]?.icon"
              >
                {{ t.states?.[token.state] ?? token.state }}
              </StatusBadge>
            </td>
            <td>{{ expiryDay(token.expires_at) }}</td>
            <td>{{ day(token.last_used_at) }}</td>
            <td class="text-right">
              <span
                v-if="token.state === 'active'"
                class="inline-flex flex-wrap items-center justify-end gap-2"
              >
                <ConfirmButton
                  :label="t.rotate"
                  :question="fill(t.rotate_question, { name: token.name })"
                  :cancel="t.cancel"
                  :aria-label="fill(t.rotate_named, { name: token.name })"
                  :data-token-rotate="token.name"
                  @confirm="rotate(token)"
                />
                <ConfirmButton
                  v-if="may.revoke"
                  :label="t.revoke"
                  :question="fill(t.revoke_question, { name: token.name })"
                  :cancel="t.cancel"
                  :aria-label="fill(t.revoke_named, { name: token.name })"
                  :data-token-revoke="token.name"
                  @confirm="revoke(token)"
                />
              </span>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>

    <PagePanel :title="t.create">
      <form class="flex flex-col gap-5" data-testid="token-form" @submit.prevent="create">
        <FormField
          v-model="form.name"
          name="name"
          :label="t.name"
          :help="t.name_help"
          :error="form.errors.name"
          class="max-w-xl"
          required
          maxlength="120"
        />

        <fieldset class="flex flex-col gap-1" aria-describedby="capabilities-help">
          <legend class="text-sm font-medium">{{ t.capabilities }}</legend>
          <p id="capabilities-help" class="text-muted-foreground mb-2 text-sm">
            {{ t.capabilities_help }}
          </p>
          <!-- The whole row is the target, so the box meets the 44px minimum. -->
          <div class="grid gap-x-6 gap-y-1 md:grid-cols-2">
            <label
              v-for="capability in capabilities"
              :key="capability.id"
              :for="`capability-${capability.id}`"
              class="hover:bg-muted flex min-h-11 cursor-pointer items-start gap-3 rounded-md px-2 py-2"
            >
              <Checkbox
                :id="`capability-${capability.id}`"
                class="mt-0.5"
                :model-value="form.capabilities.includes(capability.id)"
                :data-capability="capability.id"
                @update:model-value="choose(capability.id, $event)"
              />
              <span class="flex flex-col">
                <code class="font-mono text-sm">{{ capability.id }}</code>
                <span class="text-muted-foreground text-sm">{{ capability.description }}</span>
              </span>
            </label>
          </div>
          <p v-if="form.errors.capabilities" class="text-destructive text-sm" role="alert">
            {{ form.errors.capabilities }}
          </p>
        </fieldset>

        <LabelledField
          id="token-project"
          v-slot="{ field }"
          class="max-w-xl"
          :label="t.project"
          :help="t.project_help"
          :error="form.errors.project"
        >
          <NativeSelect v-bind="field" v-model="form.project" name="project">
            <option value="">{{ t.project_any }}</option>
            <option v-for="project in projects" :key="project.id" :value="project.id">
              {{ project.name }}
            </option>
          </NativeSelect>
        </LabelledField>

        <LabelledField
          id="token-expires"
          v-slot="{ field }"
          class="max-w-xs"
          :label="t.expires"
          :help="t.expires_help"
          :error="form.errors.expires_on"
        >
          <Input
            v-bind="field"
            v-model="form.expires_on"
            name="expires_on"
            type="date"
            :max="latest"
          />
        </LabelledField>

        <FormField
          v-model="form.cidr_allowlist"
          name="cidr_allowlist"
          :label="t.cidr"
          :help="t.cidr_help"
          :error="form.errors.cidr_allowlist"
          class="max-w-xl"
          maxlength="512"
        />

        <!-- RM-785 (B39-11): a refusal of this form is shown in it, not above the page. -->
        <p
          v-if="form.errors.token"
          role="alert"
          class="text-destructive text-sm"
          data-testid="create-refusal"
        >
          {{ form.errors.token }}
        </p>
        <div>
          <Button type="submit" :disabled="form.processing" data-token-create>
            <RefreshCw v-if="form.processing" aria-hidden="true" class="animate-spin" />
            {{ t.submit }}
          </Button>
        </div>
      </form>
    </PagePanel>
  </PageBody>
</template>
