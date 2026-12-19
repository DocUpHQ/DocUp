<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  RM-343: every domain's DNS records, one press away in any state, and not
  only while the domain waits. A live domain's records still have to stay
  in place, because DocUp re-checks them daily (§8.10.6), so somebody fixing
  a "DNS check failing" needs to see what should be there.

  The address DocUp gives a project has no record for its owner to add: the
  installation's own DNS covers it. Its dialog says so rather than listing
  records the owner cannot publish.
-->
<script setup>
import { FileText } from '@lucide/vue'
import DnsRecordTables from '@/Components/DnsRecordTables.vue'
import { Button } from '@/Components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/Components/ui/dialog'
import { fill } from '@/messages.js'

const props = defineProps({
  host: { type: String, required: true },
  state: { type: String, required: true },
  // From App\Domains\DnsRecordRows, or null for the address DocUp gives a project.
  dns: { type: Object, default: null },
  // The domain wording, from lang/<locale>/dashboard.php.
  t: { type: Object, required: true },
})

/* What the records are for depends on where the domain stands. */
function intro() {
  if (!props.dns) return props.t.dns_given
  if (props.state === 'pending') return props.t.dns_intro
  if (props.state === 'failing' || props.state === 'suspended') return props.t.dns_restore

  return props.t.dns_keep
}
</script>

<template>
  <Dialog>
    <DialogTrigger as-child>
      <Button
        type="button"
        variant="outline"
        size="sm"
        :aria-label="fill(t.show_dns_named, { host })"
        :data-dns-open="host"
      >
        <FileText aria-hidden="true" />
        {{ t.show_dns }}
      </Button>
    </DialogTrigger>
    <DialogContent :close-label="t.state_help.close" class="sm:max-w-3xl" :data-dns-dialog="host">
      <DialogHeader>
        <DialogTitle>{{ fill(t.dns_title, { host }) }}</DialogTitle>
        <DialogDescription>{{ intro() }}</DialogDescription>
      </DialogHeader>
      <div v-if="dns" class="overflow-x-auto">
        <DnsRecordTables :host="host" :dns="dns" :t="t" />
      </div>
    </DialogContent>
  </Dialog>
</template>
