<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  An organisation's AI agents page (SPEC 8.24.1): whether AI agents may read
  this organisation's documentation through its MCP endpoint.

  - Three choices, closed first: off, only projects marked exposed, or every
    project not marked hidden. Every choice is audited by the server.
  - What the installation allows is said beside it, so an administrator who
    turns access on while the operator has MCP off is told why nothing happens.
  - 🛑 The server decides; this page only collects the choice
    (App\Mcp\AgentAccess, the same service API v3 and the CLI call).
-->
<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import { Button } from '@/Components/ui/button'
import { NativeSelect } from '@/Components/ui/native-select'
import AgentApplications from '@/Components/AgentApplications.vue'
import { fill } from '@/messages.js'

const props = defineProps({
  organisation: { type: Object, required: true },
  // SPEC 8.24.1: { agent_access, installation: { enabled, anonymous }, endpoint }
  access: { type: Object, required: true },
  // SPEC 8.24.11 and 8.24.13, for AgentApplications.
  policy: { type: Object, required: true },
  // SPEC 8.24.12: the provider that may connect applications, and what to tell it.
  identity_provider: { type: Object, required: true },
  approvals: { type: Array, required: true },
  clients: { type: Array, required: true },
  connections: { type: Array, required: true },
  status: { type: String, default: null },
  saved: { type: Boolean, default: false },
  // §9.5.2: every string on the page, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})

// 🛑 RM-694 (§8.13.6): from flash data, which Inertia keeps out of history, so Back never shows it again.
const registered = computed(() => usePage().flash?.registered ?? null)

const choice = ref(props.access.agent_access)

// The page's own path, as every settings page does.
function save() {
  router.put(window.location.pathname, { agent_access: choice.value }, { preserveScroll: true })
}
</script>

<template>
  <Head :title="t.title" />

  <PageBody>
    <PageHeader :title="t.title" :intro="fill(t.intro, { organisation: organisation.name })">
      <Button as-child variant="outline">
        <Link :href="`/o/${organisation.slug}/agents/usage`" data-testid="agent-usage-link">{{
          t.usage
        }}</Link>
      </Button>
    </PageHeader>

    <PageNotice v-if="saved" tone="success" data-testid="agents-saved">{{ t.saved }}</PageNotice>

    <PageNotice
      v-if="!access.installation.enabled"
      tone="warning"
      role="note"
      data-testid="mcp-off"
    >
      {{ t.installation_off }}
    </PageNotice>

    <PagePanel :title="t.access_title" data-testid="agent-access">
      <template #intro>{{ t.access_intro }}</template>

      <form class="flex flex-col gap-4" @submit.prevent="save">
        <div class="flex flex-col gap-1.5">
          <label for="agent-access" class="text-sm font-medium">{{ t.access_label }}</label>
          <NativeSelect
            id="agent-access"
            v-model="choice"
            aria-describedby="agent-access-help"
            data-testid="agent-access-choice"
          >
            <option value="off">{{ t.choices.off }}</option>
            <option value="opt_in">{{ t.choices.opt_in }}</option>
            <option value="opt_out">{{ t.choices.opt_out }}</option>
          </NativeSelect>
          <p id="agent-access-help" class="text-muted-foreground text-xs">{{ t.access_help }}</p>
        </div>
        <div>
          <Button type="submit" data-testid="agent-access-save">{{ t.save }}</Button>
        </div>
      </form>
    </PagePanel>

    <PagePanel :title="t.endpoint_title" data-testid="mcp-endpoint">
      <template #intro>{{ t.endpoint_intro }}</template>
      <p class="font-mono text-sm break-all" data-testid="mcp-endpoint-url">
        {{ access.endpoint }}
      </p>
      <p v-if="access.installation.anonymous" class="text-muted-foreground mt-3 text-sm">
        {{ t.anonymous_on }}
      </p>
    </PagePanel>

    <AgentApplications
      :base="`/o/${organisation.slug}/agents`"
      :policy="policy"
      :identity-provider="identity_provider"
      :approvals="approvals"
      :clients="clients"
      :connections="connections"
      :registered="registered"
      :status="status"
      :t="t"
    />
  </PageBody>
</template>
