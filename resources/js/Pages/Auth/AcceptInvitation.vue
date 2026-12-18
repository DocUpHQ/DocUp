<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  Accepting an invitation (§8.2.4; O-01). The link
  `docup:users:invite` prints lands here.

  Signed in: one button, accepted as the signed-in person — and refused by the
  server when that is not the invited address. Signed out with no account: a
  name and a password, then the account is created and the invitation
  accepted. Signed out with an account: "sign in first", and nothing else —
  🛑 the page never sets a password on an existing account, which would make
  the link a password reset for whoever holds it.

  🛑 SPEC 8.14.12: a credential-entry page, so INSTALLATION branding only.
-->
<script setup>
import { Head, useForm } from '@inertiajs/vue3'
import FormField from '@/Components/FormField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import { Button } from '@/Components/ui/button'
import CredentialFrame from '@/Layouts/CredentialFrame.vue'
import { fill } from '@/messages.js'

const props = defineProps({
  installationName: { type: String, default: 'DocUp' },
  branding: { type: Object, required: true },
  t: { type: Object, required: true },
  code: { type: String, required: true },
  organisation: { type: String, required: true },
  role: { type: String, required: true },
  email: { type: String, required: true },
  signedInAs: { type: String, default: null },
  hasAccount: { type: Boolean, required: true },
})

const form = useForm({ name: '', password: '', password_confirmation: '' })

function accept() {
  form.post(`/invitations/${encodeURIComponent(props.code)}`, {
    onFinish: () => form.reset('password', 'password_confirmation'),
  })
}
</script>

<template>
  <Head :title="t.title">
    <link
      v-if="branding.stylesheet"
      head-key="installation-theme"
      rel="stylesheet"
      :href="branding.stylesheet"
    />
  </Head>

  <CredentialFrame :title="t.title" :branding="branding" :installation-name="installationName">
    <template #below>
      <p class="text-muted-foreground mt-1.5 text-[0.9375rem]" data-invitation-summary>
        {{ fill(t.summary, { organisation, role, email }) }}
      </p>
    </template>

    <PageNotice v-if="form.errors.invitation" lang="en" tone="danger" role="alert">
      {{ form.errors.invitation }}
    </PageNotice>

    <form v-if="signedInAs" class="flex flex-col gap-4" novalidate @submit.prevent="accept">
      <p class="text-sm">{{ fill(t.signed_in_as, { email: signedInAs }) }}</p>
      <Button type="submit" class="w-full" :disabled="form.processing">{{ t.accept }}</Button>
    </form>

    <div v-else-if="hasAccount" class="flex flex-col gap-4">
      <p class="text-sm">{{ t.sign_in_first }}</p>
      <form novalidate @submit.prevent="accept">
        <Button type="submit" class="w-full">{{ t.sign_in }}</Button>
      </form>
    </div>

    <form v-else class="flex flex-col gap-4" novalidate @submit.prevent="accept">
      <FormField
        v-model="form.name"
        :label="t.name"
        name="name"
        type="text"
        autocomplete="name"
        required
        :error="form.errors.name"
      />
      <FormField
        v-model="form.password"
        :label="t.password"
        name="password"
        type="password"
        autocomplete="new-password"
        required
        :help="t.password_help"
        :error="form.errors.password"
      />
      <FormField
        v-model="form.password_confirmation"
        :label="t.password_confirmation"
        name="password_confirmation"
        type="password"
        autocomplete="new-password"
        required
        :error="form.errors.password_confirmation"
      />
      <Button type="submit" class="w-full" :disabled="form.processing">
        {{ t.create_and_accept }}
      </Button>
    </form>
  </CredentialFrame>
</template>
