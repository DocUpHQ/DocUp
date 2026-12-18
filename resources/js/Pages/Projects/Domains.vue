<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The addresses a project is served at (§8.10, §17 P48 D2; RM-319): the one
  DocUp gives it, and any domain of the organisation's own.

  The page collects a hostname and asks; `App\Domains\Domains` decides. A
  refusal comes back in words on the field.

  - 🛑 **A domain waiting for DNS shows the exact record to add** (§8.10.8),
    and says that nothing is served from it until the record is found
    (§8.10.4). The values are text to copy, never built into a link.
  - 🛑 **Removing asks first, by name** (WCAG 3.3.4): pages stop being served
    at that address the moment it is confirmed.
  - The address DocUp gives a project is not offered for removal here. It is
    how the project is reached while a domain is still waiting for its DNS.
-->
<script setup>
import { Head, router, useForm } from '@inertiajs/vue3'
import { CircleCheck, CirclePause, CircleX, Clock, RefreshCw } from '@lucide/vue'
import { computed, ref } from 'vue'
import CodedText from '@/Components/CodedText.vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import FormField from '@/Components/FormField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { Button } from '@/Components/ui/button'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  nav: { type: Object, required: true },
  organisation: { type: Object, required: true },
  project: { type: Object, required: true },
  addresses: { type: Array, required: true },
  may: { type: Object, required: true },
  status: { type: String, default: null },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php (RM-71).
  t: { type: Object, required: true },
})

/* A domain's state as a tone and an icon, beside its name and never instead of it. */
const STATES = {
  pending: { tone: 'warning', icon: Clock },
  verified: { tone: 'success', icon: CircleCheck },
  active: { tone: 'success', icon: CircleCheck },
  failing: { tone: 'danger', icon: CircleX },
  suspended: { tone: 'neutral', icon: CirclePause },
}

/* Nothing answers at a domain in these states, so its address is not a link. */

const base = computed(() => `/o/${props.organisation.slug}/projects/${props.project.slug}/domains`)

/* Each domain once, however many of this project's addresses are on it. */
const waiting = computed(() => {
  const seen = new Set()

  return props.addresses.filter((address) => {
    if (!address.dns || seen.has(address.domain)) return false
    seen.add(address.domain)

    return true
  })
})

const form = useForm({ host: '' })

function add() {
  form.post(base.value, { preserveScroll: true, onSuccess: () => form.reset() })
}

// ── What needs no form: one press, and the server's answer above the list ───
const refusal = ref(null)
const checking = ref(null)

function check(address) {
  refusal.value = null
  checking.value = address.domain

  router.post(
    `${base.value}/${address.domain}/verify`,
    {},
    {
      preserveScroll: true,
      onError: (errors) => (refusal.value = Object.values(errors)[0] ?? null),
      onFinish: () => (checking.value = null),
    },
  )
}

function remove(address) {
  refusal.value = null

  router.delete(`${base.value}/mounts/${address.mount}`, {
    preserveScroll: true,
    onError: (errors) => (refusal.value = Object.values(errors)[0] ?? null),
  })
}
</script>

<template>
  <Head :title="`${t.title} — ${project.name}`" />

  <ProjectFrame :nav="nav" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro" />

    <PageNotice v-if="status" tone="success" data-testid="domains-status">{{ status }}</PageNotice>
    <PageNotice v-if="refusal" tone="danger" role="alert" data-testid="domains-refusal">
      {{ refusal }}
    </PageNotice>
    <PageNotice v-if="!may.manage" role="note">{{ t.no_manage }}</PageNotice>

    <PagePanel :title="t.list" flush>
      <p v-if="addresses.length === 0" class="text-muted-foreground p-5">{{ t.empty }}</p>
      <Table v-else :label="t.list" class="min-w-[44rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[36%]">{{ t.col_address }}</th>
            <th scope="col" class="w-[18%]">{{ t.col_kind }}</th>
            <th scope="col" class="w-[18%]">{{ t.col_state }}</th>
            <th v-if="may.manage" scope="col" class="w-[28%] text-right">{{ t.col_actions }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="address in addresses" :key="address.mount" :data-address-row="address.host">
            <th scope="row">
              <a
                v-if="address.url && address.serving"
                :href="address.url"
                class="text-primary font-mono font-semibold break-all underline-offset-4 hover:underline"
                >{{ address.host }}{{ address.path_prefix }}</a
              >
              <code v-else class="font-mono font-semibold break-all"
                >{{ address.host }}{{ address.path_prefix }}</code
              >
              <span class="text-muted-foreground mt-1 block text-[0.8125rem] font-normal">
                {{ t.mode_names?.[address.mode] ?? address.mode }}
              </span>
            </th>
            <td>{{ t.kind_names?.[address.kind] ?? address.kind }}</td>
            <td>
              <StatusBadge
                :tone="(STATES[address.state] ?? STATES.pending).tone"
                :icon="(STATES[address.state] ?? STATES.pending).icon"
                :data-address-state="address.state"
              >
                {{ t.state_names?.[address.state] ?? address.state }}
              </StatusBadge>
            </td>
            <td v-if="may.manage" class="text-right">
              <span class="inline-flex flex-wrap items-center justify-end gap-2">
                <Button
                  v-if="address.dns"
                  type="button"
                  variant="outline"
                  size="sm"
                  :disabled="checking === address.domain"
                  :data-address-check="address.host"
                  @click="check(address)"
                >
                  <RefreshCw aria-hidden="true" />
                  {{ t.check }}
                </Button>
                <ConfirmButton
                  v-if="address.kind !== 'default_subdomain'"
                  :label="t.remove"
                  :question="`${fill(t.remove_title, { host: address.host })} ${t.remove_body}`"
                  :cancel="t.cancel"
                  :aria-label="fill(t.remove_named, { host: address.host })"
                  :data-address-remove="address.host"
                  @confirm="remove(address)"
                />
              </span>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>

    <!-- ──────────────────────────────── §8.10.8: the record to publish ── -->
    <PagePanel
      v-for="address in waiting"
      :key="address.domain"
      :title="fill(t.dns_title, { host: address.host })"
      :intro="t.dns_intro"
      :data-dns-for="address.host"
    >
      <div class="flex flex-col gap-4">
        <Table
          :label="fill(t.dns_records, { host: address.host })"
          class="min-w-[36rem] rounded-md border"
        >
          <thead>
            <tr>
              <th scope="col" class="w-[14%]">{{ t.col_type }}</th>
              <th scope="col" class="w-[40%]">{{ t.col_name }}</th>
              <th scope="col" class="w-[46%]">{{ t.col_value }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="record in address.dns.required" :key="record.type + record.name">
              <th scope="row" class="font-mono">{{ record.type }}</th>
              <td>
                <code class="font-mono break-all">{{ record.name }}</code>
              </td>
              <td>
                <code class="font-mono break-all">{{ record.value }}</code>
              </td>
            </tr>
          </tbody>
        </Table>

        <template v-if="address.dns.alternatives.length > 0">
          <p class="text-muted-foreground text-sm">
            {{ address.dns.apex ? t.dns_route : t.dns_instead }}
          </p>
          <Table
            :label="fill(t.dns_other_records, { host: address.host })"
            class="min-w-[36rem] rounded-md border"
          >
            <thead>
              <tr>
                <th scope="col" class="w-[14%]">{{ t.col_type }}</th>
                <th scope="col" class="w-[40%]">{{ t.col_name }}</th>
                <th scope="col" class="w-[46%]">{{ t.col_value }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="record in address.dns.alternatives"
                :key="record.type + record.name + record.value"
              >
                <th scope="row" class="font-mono">{{ record.type }}</th>
                <td>
                  <code class="font-mono break-all">{{ record.name }}</code>
                </td>
                <td>
                  <code class="font-mono break-all">{{ record.value }}</code>
                </td>
              </tr>
            </tbody>
          </Table>
        </template>
      </div>
    </PagePanel>

    <PagePanel v-if="may.manage" :title="t.add_title" class="max-w-3xl">
      <form class="flex flex-col gap-4" data-testid="add-domain" @submit.prevent="add">
        <FormField
          v-model="form.host"
          name="host"
          :label="t.host"
          :error="form.errors.host"
          required
          maxlength="253"
          autocomplete="off"
          autocapitalize="none"
          spellcheck="false"
          class="[&_input]:font-mono"
        />
        <p class="text-muted-foreground -mt-2 text-sm [&_code]:font-mono">
          <CodedText :text="t.host_help" />
        </p>
        <div>
          <Button type="submit" :disabled="form.processing">{{ t.add }}</Button>
        </div>
      </form>
    </PagePanel>
  </PageBody>
</template>
