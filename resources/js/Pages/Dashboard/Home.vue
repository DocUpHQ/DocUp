<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  Where a signed-in person lands (RM-24, O-03; on the kit since RM-323): the
  organisations whose dashboards they can open. `DashboardHomeController`
  decides the list with the same rule `ResolveOrganisation` applies to each
  `/o/{organisation}` request, so every link here opens.

  Signing out and the audit export are in the shell round this page, on every
  page, so this page no longer carries its own copies of them.
-->
<script setup>
import { Head, Link, router } from '@inertiajs/vue3'
import { ChevronRight } from '@lucide/vue'
import NameMonogram from '@/Components/NameMonogram.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import { Button } from '@/Components/ui/button'
import { Card } from '@/Components/ui/card'

defineProps({
  organisations: { type: Array, required: true },
  can_export_audit: { type: Boolean, default: false },
  can_create_organisation: { type: Boolean, default: false },
  // The shared session status. The only one that lands here is the result of
  // an e-mail change, already a sentence, which no page showed (RM-784, B38-9).
  status: { type: String, default: null },
  t: { type: Object, required: true },
})

function href(organisation) {
  return `/o/${organisation.slug}`
}

/* The whole row opens the organisation; the name is the link a keyboard uses. */
function openRow(event, organisation) {
  if (event.target instanceof Element && event.target.closest('a, button')) return
  if (String(window.getSelection?.() ?? '') !== '') return

  router.visit(href(organisation))
}
</script>

<template>
  <Head :title="t.title" />
  <PageBody width="narrow">
    <PageHeader :title="t.title" :intro="organisations.length ? t.intro : undefined" />

    <PageNotice v-if="status" tone="info" data-testid="home-status">{{ status }}</PageNotice>

    <!--
      RM-316: the installation owner of a new installation used to read "an
      administrator of one can invite you", with nobody to invite them. Since
      RM-321 they create it here; the command stays beside the
      link, because it is what the operator guide's "Your first project" page
      shows.
    -->
    <Card v-if="organisations.length === 0 && can_create_organisation" class="gap-3 p-5">
      <p>{{ t.empty_owner }}</p>
      <div>
        <Button as-child data-organisation-create-link>
          <Link href="/installation/organisations">{{ t.create_organisation }}</Link>
        </Button>
      </div>
      <p class="text-muted-foreground">{{ t.empty_owner_or }}</p>
      <pre
        class="bg-muted overflow-x-auto rounded-md p-3 font-mono text-sm"
        tabindex="0"
      ><code>{{ t.empty_owner_command }}</code></pre>
      <p class="text-muted-foreground">{{ t.empty_owner_next }}</p>
    </Card>
    <Card v-else-if="organisations.length === 0" class="p-5">
      <p class="text-muted-foreground">{{ t.empty }}</p>
    </Card>

    <PagePanel v-else :title="t.title" flush>
      <ul class="divide-y">
        <li
          v-for="organisation in organisations"
          :key="organisation.slug"
          class="hover:bg-muted/50 flex cursor-pointer items-center gap-3 px-5 py-3"
          :data-organisation-row="organisation.slug"
          @click="openRow($event, organisation)"
        >
          <NameMonogram :name="organisation.name" />
          <span class="flex min-w-0 flex-1 flex-col">
            <!--
              The name is the link, and the only one in the row: a link that
              said "Open" beside each name read the same on every row.
            -->
            <span>
              <Link
                :href="href(organisation)"
                class="text-foreground inline-flex min-h-6 items-center font-semibold break-words underline-offset-4 hover:underline"
              >
                {{ organisation.name }}
              </Link>
            </span>
            <code class="text-muted-foreground font-mono text-[0.8125rem]">{{
              organisation.slug
            }}</code>
          </span>
          <ChevronRight class="text-muted-foreground size-4 shrink-0" aria-hidden="true" />
        </li>
      </ul>
    </PagePanel>

    <p v-if="can_export_audit">
      <Link
        href="/installation/audit-export"
        class="text-primary font-semibold underline-offset-4 hover:underline"
      >
        {{ t.audit_export }}
      </Link>
    </p>
  </PageBody>
</template>
