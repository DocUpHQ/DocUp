<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  SPEC 8.24.11 (RM-362): an application the organisation has not approved, or
  has refused. The reader is told which, and who decides. No link leads back
  to the application: a refused one's address is not a place to send anybody.
-->
<script setup>
import { Head } from '@inertiajs/vue3'
import { Button } from '@/Components/ui/button'
import CredentialFrame from '@/Layouts/CredentialFrame.vue'
import { fill } from '@/messages.js'

const props = defineProps({
  client: { type: String, required: true },
  host: { type: String, default: null },
  organisation: { type: String, required: true },
  refused: { type: Boolean, required: true },
  // Where the consent screen is, once an administrator approves.
  again: { type: String, required: true },
  branding: { type: Object, default: null },
  t: { type: Object, required: true },
})

const title = props.refused ? props.t.refused_title : props.t.title
const intro = fill(props.refused ? props.t.refused_intro : props.t.intro, {
  client: props.client,
  organisation: props.organisation,
})
</script>

<template>
  <Head>
    <title>{{ title }}</title>
  </Head>
  <CredentialFrame :title="title" :intro="intro" :branding="branding">
    <div class="flex flex-col gap-4 text-sm" data-testid="agent-approval" :data-refused="refused">
      <p v-if="host" class="break-words">{{ fill(t.address, { host }) }}</p>
      <p class="text-muted-foreground">{{ refused ? t.refused_later : t.later }}</p>
      <Button v-if="!refused" as-child variant="outline">
        <a :href="again">{{ t.again }}</a>
      </Button>
    </div>
  </CredentialFrame>
</template>
