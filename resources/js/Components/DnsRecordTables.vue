<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  🛑 §8.10.8: a domain's DNS records as text to copy, never built into a
  link. One copy, shown in the panel under a waiting domain and in the
  records dialog every domain has (RM-343), so the two cannot disagree.
-->
<script setup>
import { Table } from '@/Components/ui/table'
import { fill } from '@/messages.js'

defineProps({
  host: { type: String, required: true },
  // { apex, required: [{ type, name, value }], alternatives: [...] }, from App\Domains\DnsRecordRows.
  dns: { type: Object, required: true },
  // The domain wording, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})
</script>

<template>
  <div class="flex flex-col gap-4">
    <Table :label="fill(t.dns_records, { host })" class="min-w-[36rem] rounded-md border">
      <thead>
        <tr>
          <th scope="col" class="w-[14%]">{{ t.col_type }}</th>
          <th scope="col" class="w-[40%]">{{ t.col_name }}</th>
          <th scope="col" class="w-[46%]">{{ t.col_value }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="record in dns.required" :key="record.type + record.name">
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

    <template v-if="dns.alternatives.length > 0">
      <p class="text-muted-foreground text-sm">
        {{ dns.apex ? t.dns_route : t.dns_instead }}
      </p>
      <Table :label="fill(t.dns_other_records, { host })" class="min-w-[36rem] rounded-md border">
        <thead>
          <tr>
            <th scope="col" class="w-[14%]">{{ t.col_type }}</th>
            <th scope="col" class="w-[40%]">{{ t.col_name }}</th>
            <th scope="col" class="w-[46%]">{{ t.col_value }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="record in dns.alternatives" :key="record.type + record.name + record.value">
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
</template>
