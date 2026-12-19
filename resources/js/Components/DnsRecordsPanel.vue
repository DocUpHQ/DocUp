<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  🛑 §8.10.8: the DNS record a waiting domain needs, as text to copy. Shared
  by the project's and the organisation's domain pages, so both say the same
  thing about the same domain. The values are never built into a link.
-->
<script setup>
import PagePanel from '@/Components/PagePanel.vue'
import DnsRecordTables from '@/Components/DnsRecordTables.vue'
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
  <PagePanel :title="fill(t.dns_title, { host })" :intro="t.dns_intro" :data-dns-for="host">
    <DnsRecordTables :host="host" :dns="dns" :t="t" />
  </PagePanel>
</template>
