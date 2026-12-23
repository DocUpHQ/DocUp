<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  SPEC 8.24.11 and 8.24.13 (RM-362): which AI applications an organisation's
  readers may connect, who asked, which are registered, and what is connected
  now. Everything here is decided on the server; this shows it and asks.

  🛑 An application is always shown with the host its identity is on. It
  chose its own name, so approving by name alone would approve an impostor.
-->
<script setup>
import { router, useForm } from '@inertiajs/vue3'
import { CircleCheck, CircleX, Clock } from '@lucide/vue'
import AgentIdentityProvider from '@/Components/AgentIdentityProvider.vue'
import CheckField from '@/Components/CheckField.vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import FormField from '@/Components/FormField.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { Button } from '@/Components/ui/button'
import { NativeSelect } from '@/Components/ui/native-select'
import { Table } from '@/Components/ui/table'
import { Textarea } from '@/Components/ui/textarea'
import { fill } from '@/messages.js'

const props = defineProps({
  base: { type: String, required: true },
  policy: { type: Object, required: true },
  // SPEC 8.24.12, for AgentIdentityProvider.
  identityProvider: { type: Object, required: true },
  approvals: { type: Array, required: true },
  clients: { type: Array, required: true },
  connections: { type: Array, required: true },
  // { name, client_id, secret } straight after registering, and never again.
  registered: { type: Object, default: null },
  status: { type: String, default: null },
  t: { type: Object, required: true },
})

const STATES = {
  pending: { tone: 'warning', icon: Clock },
  approved: { tone: 'success', icon: CircleCheck },
  refused: { tone: 'danger', icon: CircleX },
}

const rules = useForm({
  client_policy: props.policy.client_policy,
  grant_days: String(props.policy.grant_days),
})
const register = useForm({ name: '', redirect_uris: '', confidential: false })

const keep = { preserveScroll: true }
const saveRules = () => rules.put(`${props.base}/policy`, keep)
const decide = (row, decision) =>
  router.put(`${props.base}/approvals/${row.id}`, { decision }, keep)
const create = () =>
  register.post(`${props.base}/clients`, { ...keep, onSuccess: () => register.reset() })
const remove = (row) => router.delete(`${props.base}/clients/${row.id}`, keep)
const disconnect = (row) => router.delete(`${props.base}/connections/${row.id}`, keep)

// The server's times are UTC, written without a zone.
const day = (value) => new Date(`${value.replace(' ', 'T')}Z`).toLocaleDateString()
</script>

<template>
  <PageNotice v-if="status" tone="success" data-testid="agents-status">{{
    t.statuses[status]
  }}</PageNotice>
  <PageNotice
    v-if="registered"
    tone="warning"
    :title="
      fill(registered.secret ? t.registered_title : t.registered_public, { name: registered.name })
    "
    data-testid="registered-client"
  >
    <dl class="grid gap-2">
      <div>
        <dt>{{ t.client_id }}</dt>
        <dd class="text-foreground font-mono break-all">{{ registered.client_id }}</dd>
      </div>
      <div v-if="registered.secret">
        <dt>{{ t.secret }}</dt>
        <dd class="text-foreground font-mono break-all">{{ registered.secret }}</dd>
      </div>
    </dl>
  </PageNotice>

  <PagePanel :title="t.policy_title" data-testid="client-policy">
    <template #intro>{{ t.policy_intro }}</template>
    <form class="flex max-w-xl flex-col gap-5" @submit.prevent="saveRules">
      <LabelledField v-slot="{ field }" :label="t.policy_label">
        <NativeSelect v-bind="field" v-model="rules.client_policy" name="client_policy">
          <option value="approved">{{ t.policies.approved }}</option>
          <option value="any">{{ t.policies.any }}</option>
        </NativeSelect>
      </LabelledField>
      <FormField
        v-model="rules.grant_days"
        name="grant_days"
        type="number"
        min="1"
        :max="policy.grant_days_max"
        required
        :label="t.grant_days_label"
        :help="fill(t.grant_days_help, { max: policy.grant_days_max })"
        :error="rules.errors.grant_days"
      />
      <div>
        <Button type="submit" :disabled="rules.processing">{{ t.save }}</Button>
      </div>
    </form>
  </PagePanel>

  <AgentIdentityProvider :base="base" :provider="identityProvider" :t="t" />

  <PagePanel :title="t.approvals_title" data-testid="client-approvals" flush>
    <p v-if="approvals.length === 0" class="text-muted-foreground p-5 text-sm">
      {{ t.approvals_none }}
    </p>
    <Table v-else :label="t.approvals_title" class="min-w-[40rem]">
      <thead>
        <tr>
          <th scope="col">{{ t.col_application }}</th>
          <th scope="col">{{ t.col_state }}</th>
          <th scope="col">{{ t.col_requested }}</th>
          <th scope="col" class="text-right">{{ t.col_actions }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in approvals" :key="row.id" :data-approval="row.client_id">
          <th scope="row">
            {{ row.name }}
            <span class="text-muted-foreground block text-xs font-normal break-all">{{
              row.client_id
            }}</span>
          </th>
          <td>
            <StatusBadge :tone="STATES[row.state].tone" :icon="STATES[row.state].icon">{{
              t.states[row.state]
            }}</StatusBadge>
          </td>
          <td>{{ day(row.requested_at) }}</td>
          <td class="text-right">
            <span class="inline-flex flex-wrap justify-end gap-2">
              <ConfirmButton
                v-if="row.state !== 'approved'"
                :label="t.approve"
                :question="fill(t.approve_question, { name: row.name, host: row.host })"
                :cancel="t.cancel"
                :aria-label="fill(t.approve_named, { name: row.name })"
                @confirm="decide(row, 'approve')"
              />
              <ConfirmButton
                v-if="row.state !== 'refused'"
                :label="t.refuse"
                :question="fill(t.refuse_question, { name: row.name })"
                :cancel="t.cancel"
                :aria-label="fill(t.refuse_named, { name: row.name })"
                @confirm="decide(row, 'refuse')"
              />
            </span>
          </td>
        </tr>
      </tbody>
    </Table>
  </PagePanel>

  <PagePanel :title="t.connections_title" data-testid="agent-connections" flush>
    <template #intro>{{ t.connections_intro }}</template>
    <p v-if="connections.length === 0" class="text-muted-foreground p-5 text-sm">
      {{ t.connections_none }}
    </p>
    <Table v-else :label="t.connections_title" class="min-w-[44rem]">
      <thead>
        <tr>
          <th scope="col">{{ t.col_application }}</th>
          <th scope="col">{{ t.col_reader }}</th>
          <th scope="col">{{ t.col_granted }}</th>
          <th scope="col">{{ t.col_used }}</th>
          <th scope="col">{{ t.col_expires }}</th>
          <th scope="col" class="text-right">{{ t.col_actions }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in connections" :key="row.id" :data-connection="row.id">
          <th scope="row">
            {{ row.client }}
            <span v-if="row.host" class="text-muted-foreground block text-xs font-normal">{{
              row.host
            }}</span>
          </th>
          <td>
            {{ row.reader }}
            <span v-if="row.binding" class="text-muted-foreground block text-xs">{{
              fill(row.agreed_by === 'identity_provider' ? t.by_provider : t.via, {
                binding: row.binding,
              })
            }}</span>
          </td>
          <td>{{ day(row.granted_at) }}</td>
          <td>{{ row.last_used_at ? day(row.last_used_at) : t.never }}</td>
          <td>{{ day(row.expires_at) }}</td>
          <td class="text-right">
            <ConfirmButton
              :label="t.disconnect"
              :question="
                fill(
                  row.agreed_by === 'identity_provider'
                    ? t.disconnect_provider_question
                    : t.disconnect_question,
                  { name: row.client },
                )
              "
              :cancel="t.cancel"
              :aria-label="fill(t.disconnect_named, { name: `${row.client}, ${row.reader}` })"
              @confirm="disconnect(row)"
            />
          </td>
        </tr>
      </tbody>
    </Table>
  </PagePanel>

  <PagePanel :title="t.clients_title" data-testid="registered-clients" flush>
    <template #intro>{{ t.clients_intro }}</template>
    <p v-if="clients.length === 0" class="text-muted-foreground p-5 text-sm">
      {{ t.clients_none }}
    </p>
    <Table v-else :label="t.clients_title" class="min-w-[40rem]">
      <thead>
        <tr>
          <th scope="col">{{ t.client_name }}</th>
          <th scope="col">{{ t.col_client_id }}</th>
          <th scope="col">{{ t.col_secret }}</th>
          <th scope="col" class="text-right">{{ t.col_actions }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in clients" :key="row.id" :data-client="row.client_id">
          <th scope="row">{{ row.name }}</th>
          <td class="font-mono text-sm break-all">{{ row.client_id }}</td>
          <td>{{ row.confidential ? t.secret_yes : t.secret_no }}</td>
          <td class="text-right">
            <ConfirmButton
              :label="t.remove"
              :question="fill(t.remove_question, { name: row.name })"
              :cancel="t.cancel"
              :aria-label="fill(t.remove_named, { name: row.name })"
              @confirm="remove(row)"
            />
          </td>
        </tr>
      </tbody>
    </Table>
  </PagePanel>

  <PagePanel :title="t.register_title" data-testid="register-client">
    <form class="flex max-w-xl flex-col gap-5" @submit.prevent="create">
      <FormField
        v-model="register.name"
        name="name"
        :label="t.client_name"
        :error="register.errors.name"
        required
        maxlength="120"
      />
      <div class="flex flex-col gap-1.5">
        <label for="agent-redirects" class="text-sm font-medium">{{ t.redirects }}</label>
        <Textarea
          id="agent-redirects"
          v-model="register.redirect_uris"
          name="redirect_uris"
          rows="3"
          class="font-mono"
          required
          :aria-describedby="
            register.errors.redirect_uris
              ? 'agent-redirects-help agent-redirects-error'
              : 'agent-redirects-help'
          "
          :aria-invalid="register.errors.redirect_uris ? 'true' : undefined"
        />
        <p id="agent-redirects-help" class="text-muted-foreground text-sm">
          {{ t.redirects_help }}
        </p>
        <p
          v-if="register.errors.redirect_uris"
          id="agent-redirects-error"
          role="alert"
          class="text-destructive text-sm"
        >
          {{ register.errors.redirect_uris }}
        </p>
      </div>
      <CheckField v-model="register.confidential" name="confidential" :help="t.confidential_help">{{
        t.confidential
      }}</CheckField>
      <div>
        <Button type="submit" :disabled="register.processing">{{ t.register }}</Button>
      </div>
    </form>
  </PagePanel>
</template>
