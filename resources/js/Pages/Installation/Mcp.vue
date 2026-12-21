<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  SPEC 8.24.13's installation page (RM-362): whether AI agents may connect at
  all, whether they may without signing in, which web origins may call the
  endpoint, and which applications are refused everywhere.

  🛑 The page decides nothing. App\Mcp\McpSettings and App\OAuth\ClientBlocks
  do, for this page and for `docup:mcp` alike.
-->
<script setup>
import { Head, router, useForm } from '@inertiajs/vue3'
import CheckField from '@/Components/CheckField.vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import FormField from '@/Components/FormField.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import { Button } from '@/Components/ui/button'
import { Table } from '@/Components/ui/table'
import { Textarea } from '@/Components/ui/textarea'
import { fill } from '@/messages.js'

const props = defineProps({
  // { enabled, anonymous, origins }
  settings: { type: Object, required: true },
  // [{ id, kind: 'client' | 'host', value, created_at }]
  blocks: { type: Array, required: true },
  status: { type: String, default: null },
  t: { type: Object, required: true },
})

const form = useForm({
  enabled: props.settings.enabled,
  anonymous: props.settings.anonymous,
  origins: props.settings.origins.join('\n'),
})
const block = useForm({ value: '' })

const save = () => form.put('/installation/mcp', { preserveScroll: true })
const add = () =>
  block.post('/installation/mcp/blocks', { preserveScroll: true, onSuccess: () => block.reset() })
const lift = (row) => router.delete(`/installation/mcp/blocks/${row.id}`, { preserveScroll: true })
</script>

<template>
  <Head>
    <title>{{ t.title }}</title>
  </Head>
  <PageBody width="narrow">
    <PageHeader :title="t.title" :intro="t.intro" />
    <PageNotice v-if="status" tone="success" data-testid="mcp-status">{{
      t.statuses[status]
    }}</PageNotice>

    <PagePanel :title="t.settings" data-testid="mcp-settings">
      <form class="flex flex-col gap-5" @submit.prevent="save">
        <CheckField v-model="form.enabled" name="enabled" :help="t.enabled_help">{{
          t.enabled
        }}</CheckField>
        <CheckField v-model="form.anonymous" name="anonymous" :help="t.anonymous_help">{{
          t.anonymous
        }}</CheckField>
        <div class="flex flex-col gap-1.5">
          <label for="mcp-origins" class="text-sm font-medium">{{ t.origins }}</label>
          <Textarea
            id="mcp-origins"
            v-model="form.origins"
            name="origins"
            rows="3"
            class="font-mono"
            :aria-describedby="
              form.errors.origins ? 'mcp-origins-help mcp-origins-error' : 'mcp-origins-help'
            "
            :aria-invalid="form.errors.origins ? 'true' : undefined"
          />
          <p id="mcp-origins-help" class="text-muted-foreground text-sm">{{ t.origins_help }}</p>
          <p
            v-if="form.errors.origins"
            id="mcp-origins-error"
            role="alert"
            class="text-destructive text-sm"
          >
            {{ form.errors.origins }}
          </p>
        </div>
        <div>
          <Button type="submit" :disabled="form.processing">{{ t.save }}</Button>
        </div>
      </form>
    </PagePanel>

    <PagePanel :title="t.blocks" data-testid="mcp-blocks">
      <template #intro>{{ t.blocks_intro }}</template>
      <p v-if="blocks.length === 0" class="text-muted-foreground mb-5 text-sm">
        {{ t.blocks_none }}
      </p>
      <Table v-else :label="t.blocks" class="mb-5">
        <thead>
          <tr>
            <th scope="col">{{ t.col_blocked }}</th>
            <th scope="col">{{ t.col_kind }}</th>
            <th scope="col" class="text-right">{{ t.col_actions }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in blocks" :key="row.id" :data-block="row.value">
            <th scope="row" class="font-mono text-sm break-all">{{ row.value }}</th>
            <td>{{ t.kinds[row.kind] }}</td>
            <td class="text-right">
              <ConfirmButton
                :label="t.unblock"
                :question="fill(t.unblock_question, { value: row.value })"
                :cancel="t.cancel"
                :aria-label="fill(t.unblock_named, { value: row.value })"
                @confirm="lift(row)"
              />
            </td>
          </tr>
        </tbody>
      </Table>
      <form class="flex flex-col gap-4" @submit.prevent="add">
        <FormField
          v-model="block.value"
          name="value"
          :label="t.block_label"
          :help="t.block_help"
          :error="block.errors.value"
          required
          maxlength="2048"
        />
        <div>
          <Button type="submit" variant="destructive" :disabled="block.processing">{{
            t.block
          }}</Button>
        </div>
      </form>
    </PagePanel>
  </PageBody>
</template>
