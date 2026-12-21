<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The signed-in person's own account (RM-318, on the kit since RM-323; §17
  P48).

  🛑 The password form posts to Fortify's `PUT /user/password`, whose action
  checks the current password, audits the change and ends the account's other
  sessions (§8.13.3). This page adds no rule of its own. Fortify answers with
  the `updatePassword` error bag, and `status: password-updated` on success.
-->
<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3'
import { ShieldAlert, ShieldCheck } from '@lucide/vue'
import { computed } from 'vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import FormField from '@/Components/FormField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import StatusLine from '@/Components/StatusLine.vue'
import { Button } from '@/Components/ui/button'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

defineProps({
  account: { type: Object, required: true },
  two_factor: { type: Boolean, required: true },
  // SPEC 8.24.13: [{ id, client, host, organisation, granted_at, last_used_at }]
  agents: { type: Array, default: () => [] },
  t: { type: Object, required: true },
})

const page = usePage()
const updated = computed(() => page.props.status === 'password-updated')

const password = useForm({
  current_password: '',
  password: '',
  password_confirmation: '',
})

const disconnected = computed(() => page.props.status === 'agent-disconnected')

function disconnect(agent) {
  router.delete(`/account/agents/${agent.id}`, { preserveScroll: true })
}

const day = (value) => new Date(`${value.replace(' ', 'T')}Z`).toLocaleDateString()

function changePassword() {
  password.put('/user/password', {
    errorBag: 'updatePassword',
    preserveScroll: true,
    onSuccess: () => password.reset(),
    onError: () => password.reset('password', 'password_confirmation'),
  })
}
</script>

<template>
  <Head :title="t.title" />
  <PageBody width="narrow">
    <PageHeader :title="t.title" :intro="t.intro" />

    <!-- Good news waits its turn: a status, not an alert (WCAG 4.1.3). -->
    <PageNotice v-if="updated" tone="success" data-password-updated>{{
      t.password_updated
    }}</PageNotice>

    <PagePanel :title="t.profile">
      <dl class="grid gap-4 sm:grid-cols-2">
        <div>
          <dt class="text-muted-foreground text-sm">{{ t.name }}</dt>
          <dd class="mt-1 font-medium break-words">{{ account.name }}</dd>
        </div>
        <div>
          <dt class="text-muted-foreground text-sm">{{ t.email }}</dt>
          <dd class="mt-1 font-medium break-all">{{ account.email }}</dd>
        </div>
      </dl>
    </PagePanel>

    <PagePanel :title="t.password" :intro="t.password_intro">
      <form class="grid max-w-md gap-4" data-password-form @submit.prevent="changePassword">
        <FormField
          v-model="password.current_password"
          :label="t.current_password"
          name="current_password"
          type="password"
          autocomplete="current-password"
          required
          :error="password.errors.current_password"
        />
        <FormField
          v-model="password.password"
          :label="t.new_password"
          name="password"
          type="password"
          autocomplete="new-password"
          required
          :help="t.password_help"
          :error="password.errors.password"
        />
        <FormField
          v-model="password.password_confirmation"
          :label="t.confirm_password"
          name="password_confirmation"
          type="password"
          autocomplete="new-password"
          required
          :error="password.errors.password_confirmation"
        />
        <div>
          <Button type="submit" :disabled="password.processing">{{ t.save_password }}</Button>
        </div>
      </form>
    </PagePanel>

    <PagePanel :title="t.two_factor">
      <div class="flex flex-col items-start gap-4">
        <StatusLine
          :tone="two_factor ? 'success' : 'warning'"
          :icon="two_factor ? ShieldCheck : ShieldAlert"
          data-two-factor-state
        >
          {{ two_factor ? t.two_factor_on : t.two_factor_off }}
        </StatusLine>
        <Button as-child variant="outline">
          <Link href="/account/two-factor">{{
            two_factor ? t.two_factor_manage : t.two_factor_enable
          }}</Link>
        </Button>
      </div>
    </PagePanel>

    <PagePanel :title="t.agents" data-testid="connected-agents">
      <template #intro>{{ t.agents_intro }}</template>
      <PageNotice v-if="disconnected" tone="success" class="mb-4">{{
        t.agents_disconnected
      }}</PageNotice>
      <p v-if="agents.length === 0" class="text-muted-foreground text-sm">{{ t.agents_none }}</p>
      <Table v-else :label="t.agents">
        <thead>
          <tr>
            <th scope="col">{{ t.agents_application }}</th>
            <th scope="col">{{ t.agents_organisation }}</th>
            <th scope="col">{{ t.agents_granted }}</th>
            <th scope="col">{{ t.agents_used }}</th>
            <th scope="col" class="text-right">{{ t.agents_actions }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="agent in agents" :key="agent.id" :data-agent="agent.client">
            <th scope="row">
              {{ agent.client }}
              <span v-if="agent.host" class="text-muted-foreground block text-xs font-normal">{{
                agent.host
              }}</span>
            </th>
            <td>{{ agent.organisation }}</td>
            <td>{{ day(agent.granted_at) }}</td>
            <td>{{ agent.last_used_at ? day(agent.last_used_at) : t.agents_never }}</td>
            <td class="text-right">
              <ConfirmButton
                :label="t.agents_disconnect"
                :question="fill(t.agents_disconnect_question, { name: agent.client })"
                :cancel="t.cancel"
                :aria-label="fill(t.agents_disconnect_named, { name: agent.client })"
                @confirm="disconnect(agent)"
              />
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>
  </PageBody>
</template>
