<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  SPEC 8.24.8's sign-in choice: the reader an AI agent will act for says how
  they sign in. DocUp's own account is always offered, then each of the
  organisation's OIDC, SAML and password bindings of installation or
  organisation scope.

  🛑 Every link is the server's. `choices` names each leg and the binding it
  is for; the page adds nothing a reader could change. Which bindings are
  offered, and that the one chosen is one of them, is decided again on the
  server when the leg starts.

  🛑 Plain links, not Inertia visits: each leg may leave for an identity
  provider, which Inertia's XHR cannot follow.

  Installation branding only, as on every page before sign-in (SPEC 8.14.12).
  The organisation is named in the text because the reader must know whose
  documentation they are about to share; consent names it again.
-->
<script setup>
import { Head } from '@inertiajs/vue3'
import { Button } from '@/Components/ui/button'
import CredentialFrame from '@/Layouts/CredentialFrame.vue'

const props = defineProps({
  client: { type: String, required: true },
  organisation: { type: String, required: true },
  // [{ kind: 'docup' | 'oidc' | 'saml' | 'password', name, href }]
  choices: { type: Array, required: true },
  branding: { type: Object, default: null },
  t: { type: Object, required: true },
})

const intro = props.t.intro
  .replace(':client', props.client)
  .replace(':organisation', props.organisation)

const label = (choice) => (props.t[choice.kind] ?? props.t.oidc).replace(':name', choice.name)
</script>

<template>
  <Head>
    <title>{{ t.title }}</title>
  </Head>
  <CredentialFrame :title="t.title" :intro="intro" :branding="branding">
    <ul class="space-y-3" data-testid="agent-sign-in-choices">
      <li v-for="choice in choices" :key="choice.href">
        <Button as-child :variant="choice.kind === 'docup' ? 'default' : 'outline'" class="w-full">
          <a :href="choice.href" :data-kind="choice.kind">{{ label(choice) }}</a>
        </Button>
      </li>
    </ul>
    <p class="text-muted-foreground mt-6 text-sm">{{ t.next }}</p>
  </CredentialFrame>
</template>
