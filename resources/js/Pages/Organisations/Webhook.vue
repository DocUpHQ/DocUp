<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  One outgoing webhook endpoint and its delivery log (§8.19.4; §17 P48 D3,
  RM-320).

  - 🛑 The signing secret is shown once, on the page its creation or
    rotation returns to, with a copy button. DocUp keeps only the encrypted
    copy it signs with.
  - Pausing, sending again, a new secret and deleting are a manager's;
    a new secret and deleting ask first (WCAG 3.3.4).
  - A delivery that gave up can be sent again, after asking; what was sent
    is shown to a manager, who could read it off the receiver anyway.
-->
<script setup>
import { Head, Link, router } from '@inertiajs/vue3'
import { ArrowLeft, Copy } from '@lucide/vue'
import { ref } from 'vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { Button } from '@/Components/ui/button'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  endpoint: { type: Object, required: true },
  deliveries: { type: Array, required: true },
  secret: { type: String, default: null },
  may: { type: Object, required: true },
  status: { type: String, default: null },
  errors: { type: Object, default: () => ({}) },
  t: { type: Object, required: true },
})

const STATE_TONES = { active: 'success', disabled: 'neutral', auto_disabled: 'danger' }
const DELIVERY_TONES = { pending: 'info', delivering: 'info', delivered: 'success', dead: 'danger' }

const base = `/o/${props.organisation.slug}/webhooks/${props.endpoint.id}`

function setState(state) {
  router.patch(base, { state }, { preserveScroll: true })
}

function rotate() {
  router.post(`${base}/secret`, {}, { preserveScroll: true })
}

function remove() {
  router.delete(base)
}

function replay(delivery) {
  router.post(`${base}/deliveries/${delivery.id}/replay`, {}, { preserveScroll: true })
}

const copied = ref(false)

async function copy() {
  await navigator.clipboard?.writeText(props.secret)
  copied.value = true
}
</script>

<template>
  <Head :title="endpoint.label || endpoint.url" />

  <PageBody>
    <div>
      <Button as-child variant="ghost" size="sm">
        <Link :href="`/o/${organisation.slug}/webhooks`">
          <ArrowLeft aria-hidden="true" />
          {{ t.back }}
        </Link>
      </Button>
    </div>
    <PageHeader :title="endpoint.label || endpoint.url" />

    <PageNotice v-if="status" tone="success" data-testid="webhook-status">
      {{ t.status?.[status] ?? status }}
    </PageNotice>
    <PageNotice v-if="errors.webhook" tone="danger" role="alert" data-testid="webhook-refusal">
      {{ errors.webhook }}
    </PageNotice>
    <PageNotice v-if="secret" tone="warning" :title="t.secret_title" data-testid="webhook-secret">
      <span class="flex flex-col gap-3">
        <span>{{ t.secret_body }}</span>
        <span class="flex flex-wrap items-center gap-3">
          <code class="text-foreground font-mono break-all">{{ secret }}</code>
          <Button type="button" variant="outline" size="sm" data-secret-copy @click="copy">
            <Copy aria-hidden="true" />
            {{ t.copy }}
          </Button>
          <span role="status">{{ copied ? t.copied : '' }}</span>
        </span>
      </span>
    </PageNotice>

    <PagePanel :title="t.details">
      <dl class="grid gap-x-6 gap-y-3 sm:grid-cols-[12rem_1fr]">
        <dt class="text-muted-foreground text-sm">{{ t.col_state }}</dt>
        <dd>
          <StatusBadge :tone="STATE_TONES[endpoint.state] ?? 'neutral'" data-endpoint-state>
            {{ t.states?.[endpoint.state] ?? endpoint.state }}
          </StatusBadge>
        </dd>
        <dt class="text-muted-foreground text-sm">{{ t.detail_url }}</dt>
        <dd class="font-mono text-sm break-all">{{ endpoint.url }}</dd>
        <dt class="text-muted-foreground text-sm">{{ t.detail_shape }}</dt>
        <dd>{{ t.shapes?.[endpoint.shape] ?? endpoint.shape }}</dd>
        <dt class="text-muted-foreground text-sm">{{ t.detail_project }}</dt>
        <dd>
          {{ endpoint.project === null ? t.all_projects : endpoint.project || t.project_hidden }}
        </dd>
        <dt class="text-muted-foreground text-sm">{{ t.detail_events }}</dt>
        <dd>
          <ul class="flex flex-col gap-1">
            <li v-for="event in endpoint.events" :key="event">{{ event }}</li>
          </ul>
        </dd>
        <dt class="text-muted-foreground text-sm">{{ t.detail_failures }}</dt>
        <dd>{{ endpoint.failures }}</dd>
        <dt class="text-muted-foreground text-sm">{{ t.detail_success }}</dt>
        <dd>{{ endpoint.last_success_at ?? t.never }}</dd>
      </dl>

      <div v-if="may.manage" class="mt-6 flex flex-wrap gap-3">
        <Button
          v-if="endpoint.state === 'active'"
          type="button"
          variant="outline"
          size="sm"
          data-endpoint-pause
          @click="setState('disabled')"
        >
          {{ t.pause }}
        </Button>
        <Button
          v-else
          type="button"
          variant="outline"
          size="sm"
          data-endpoint-resume
          @click="setState('active')"
        >
          {{ t.resume }}
        </Button>
        <ConfirmButton
          :label="t.rotate"
          :question="t.rotate_question"
          :cancel="t.cancel"
          variant="outline"
          data-endpoint-rotate
          @confirm="rotate"
        />
        <ConfirmButton
          :label="t.delete"
          :question="t.delete_question"
          :cancel="t.cancel"
          data-endpoint-delete
          @confirm="remove"
        />
      </div>
    </PagePanel>

    <PagePanel :title="t.deliveries" flush>
      <p v-if="deliveries.length === 0" class="text-muted-foreground p-5">
        {{ t.deliveries_empty }}
      </p>
      <Table v-else :label="t.deliveries" class="min-w-[48rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[30%]">{{ t.col_event }}</th>
            <th scope="col" class="w-[18%]">{{ t.col_sent }}</th>
            <th scope="col" class="w-[36%]">{{ t.col_result }}</th>
            <th scope="col" class="w-[16%] text-right">{{ t.col_actions }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="delivery in deliveries" :key="delivery.id" :data-delivery="delivery.id">
            <th scope="row">
              <span class="block">{{ delivery.event }}</span>
              <span v-if="delivery.replay" class="text-muted-foreground block text-sm font-normal">
                {{ t.replayed }}
              </span>
            </th>
            <td>{{ delivery.created_at }}</td>
            <td>
              <span class="flex flex-col gap-1">
                <StatusBadge :tone="DELIVERY_TONES[delivery.state] ?? 'neutral'">
                  {{ t.delivery_states?.[delivery.state] ?? delivery.state }}
                </StatusBadge>
                <span class="text-muted-foreground text-sm">
                  {{ delivery.attempts_label }}
                  <template v-if="delivery.response_status">
                    · {{ fill(t.response, { status: delivery.response_status }) }}
                  </template>
                </span>
                <span v-if="delivery.failure" class="text-sm break-all">{{
                  delivery.failure
                }}</span>
                <details v-if="delivery.body" class="text-sm">
                  <summary class="min-h-11 cursor-pointer py-2">{{ t.body }}</summary>
                  <pre
                    class="bg-muted overflow-x-auto rounded-md p-3 font-mono text-xs whitespace-pre-wrap break-all"
                    >{{ delivery.body }}</pre>
                </details>
              </span>
            </td>
            <td class="text-right">
              <ConfirmButton
                v-if="delivery.replayable"
                :label="t.replay"
                :question="t.replay_question"
                :cancel="t.cancel"
                variant="outline"
                size="sm"
                :aria-label="fill(t.replay_named, { event: delivery.event })"
                :data-delivery-replay="delivery.id"
                @confirm="replay(delivery)"
              />
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>
  </PageBody>
</template>
