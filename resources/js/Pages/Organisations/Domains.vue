<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  Every domain the organisation holds (§8.10, §17 P48 D3; RM-320), the
  projects each serves, and, for somebody who manages them, adding one,
  checking its DNS and giving one up. Attaching a domain to a project stays
  on that project's Domains page.

  - 🛑 A domain waiting for DNS shows the exact record to add (§8.10.8).
  - 🛑 Giving a domain up asks first, by name (WCAG 3.3.4): every project
    served there stops being served there the moment it is confirmed.
  - The address DocUp gives a project is listed but never offered for
    release: it is how the project is reached while its own domain waits.
-->
<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { CircleCheck, CirclePause, CircleX, Clock, FileText, RefreshCw } from '@lucide/vue'
import { computed, ref } from 'vue'
import CodedText from '@/Components/CodedText.vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import DnsRecordsPanel from '@/Components/DnsRecordsPanel.vue'
import FormField from '@/Components/FormField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import DomainStateHelp from '@/Components/DomainStateHelp.vue'
import StatusBadge from '@/Components/StatusBadge.vue'
import { Button } from '@/Components/ui/button'
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  domains: { type: Array, required: true },
  may: { type: Object, required: true },
  status: { type: String, default: null },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php.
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

const base = computed(() => `/o/${props.organisation.slug}/domains`)
const waiting = computed(() => props.domains.filter((domain) => domain.dns))
const own = (domain) => domain.kind !== 'default_subdomain'

const form = useForm({ host: '' })

function add() {
  form.post(base.value, { preserveScroll: true, onSuccess: () => form.reset() })
}

// ── One press each, and the server's answer above the list ──────────────────
const refusal = ref(null)
const checking = ref(null)

function check(domain) {
  refusal.value = null
  checking.value = domain.id

  router.post(
    `${base.value}/${domain.id}/verify`,
    {},
    {
      preserveScroll: true,
      onError: (errors) => (refusal.value = Object.values(errors)[0] ?? null),
      onFinish: () => (checking.value = null),
    },
  )
}

function release(domain) {
  refusal.value = null

  router.delete(`${base.value}/${domain.id}`, {
    preserveScroll: true,
    onError: (errors) => (refusal.value = Object.values(errors)[0] ?? null),
  })
}
</script>

<template>
  <Head :title="t.title" />

  <PageBody>
    <PageHeader :title="t.title" :intro="t.intro" />

    <PageNotice v-if="status" tone="success" data-testid="domains-status">{{ status }}</PageNotice>
    <PageNotice v-if="refusal" tone="danger" role="alert" data-testid="domains-refusal">
      {{ refusal }}
    </PageNotice>
    <PageNotice v-if="!may.manage" role="note">{{ t.no_manage }}</PageNotice>

    <PagePanel :title="t.list" flush>
      <p v-if="domains.length === 0" class="text-muted-foreground p-5">{{ t.empty }}</p>
      <Table v-else :label="t.list" class="min-w-[48rem]">
        <thead>
          <tr>
            <th scope="col" class="w-[30%]">{{ t.col_address }}</th>
            <th scope="col" class="w-[18%]">{{ t.col_state }}</th>
            <th scope="col" class="w-[26%]">{{ t.col_projects }}</th>
            <th v-if="may.manage" scope="col" class="w-[26%] text-right">{{ t.col_actions }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="domain in domains" :key="domain.id" :data-domain-row="domain.host">
            <th scope="row">
              <code class="font-mono font-semibold break-all">{{ domain.host }}</code>
              <span class="text-muted-foreground mt-1 block text-[0.8125rem] font-normal">
                {{ t.kind_names?.[domain.kind] ?? domain.kind }}
              </span>
            </th>
            <td>
              <StatusBadge
                :tone="(STATES[domain.state] ?? STATES.pending).tone"
                :icon="(STATES[domain.state] ?? STATES.pending).icon"
                :data-domain-state="domain.state"
              >
                {{ t.state_names?.[domain.state] ?? domain.state }}
              </StatusBadge>
              <DomainStateHelp :state="domain.state" :host="domain.host" :t="t" />
            </td>
            <td>
              <ul v-if="domain.projects.length > 0" class="flex flex-col gap-1">
                <li v-for="project in domain.projects" :key="project.slug">
                  <Link
                    :href="`/o/${organisation.slug}/projects/${project.slug}/domains`"
                    class="text-primary font-medium underline-offset-4 hover:underline"
                  >
                    {{ project.name }}
                  </Link>
                </li>
              </ul>
              <span v-else class="text-muted-foreground">{{ t.no_projects }}</span>
            </td>
            <td v-if="may.manage" class="text-right">
              <span v-if="own(domain)" class="inline-flex flex-wrap items-center justify-end gap-2">
                <Button
                  v-if="domain.dns"
                  as="a"
                  :href="`#dns-${domain.id}`"
                  variant="outline"
                  size="sm"
                  :aria-label="fill(t.show_dns_named, { host: domain.host })"
                  :data-domain-show-dns="domain.host"
                >
                  <FileText aria-hidden="true" />
                  {{ t.show_dns }}
                </Button>
                <Button
                  v-if="domain.dns"
                  type="button"
                  variant="outline"
                  size="sm"
                  :disabled="checking === domain.id"
                  :data-domain-check="domain.host"
                  @click="check(domain)"
                >
                  <RefreshCw aria-hidden="true" />
                  {{ t.check }}
                </Button>
                <ConfirmButton
                  :label="t.release"
                  :question="fill(t.release_question, { host: domain.host })"
                  :cancel="t.cancel"
                  :aria-label="fill(t.release_named, { host: domain.host })"
                  :data-domain-release="domain.host"
                  @confirm="release(domain)"
                />
              </span>
            </td>
          </tr>
        </tbody>
      </Table>
    </PagePanel>

    <!-- ──────────────────────────────── §8.10.8: the record to publish ── -->
    <DnsRecordsPanel
      v-for="domain in waiting"
      :id="`dns-${domain.id}`"
      :key="domain.id"
      :host="domain.host"
      :dns="domain.dns"
      :t="t"
    />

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
          <CodedText :text="t.add_help" />
        </p>
        <div>
          <Button type="submit" :disabled="form.processing">{{ t.add }}</Button>
        </div>
      </form>
    </PagePanel>
  </PageBody>
</template>
