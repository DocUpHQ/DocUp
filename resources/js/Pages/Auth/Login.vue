<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The dashboard sign-in page. It posts to Fortify's `POST /login`, which owns
  the password check, the throttle and the hand-off to the TOTP challenge.

  🛑 RM-21 (D1-09): the form submits, its button is enabled and its inputs are
  named. A page that renders and cannot sign anybody in passes every test that
  only renders it, which is why CI's browser job signs in through this page.

  🛑 Inertia's `useForm`, not a plain form post, because Inertia sends the
  XSRF-TOKEN cookie back as a header. The CSRF check then rests on a token,
  not only on the browser's Sec-Fetch-Site header.

  🛑 SPEC 8.14.12: a credential-entry page carries INSTALLATION branding only,
  never a project's or an organisation's. A tenant-controlled domain must never
  be able to present a DocUp-styled login form. There is deliberately no
  per-project theming hook on this component: `branding` comes from
  `CredentialPageBranding`, which resolves the installation theme alone.
-->
<script setup>
import { Head, useForm } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import FormField from '@/Components/FormField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/Components/ui/alert-dialog'
import { Button } from '@/Components/ui/button'
import {
  Toast,
  ToastClose,
  ToastDescription,
  ToastProvider,
  ToastViewport,
} from '@/Components/ui/toast'
import CredentialFrame from '@/Layouts/CredentialFrame.vue'

const props = defineProps({
  installationName: { type: String, default: 'DocUp' },
  branding: { type: Object, required: true },
  locale: { type: String, default: 'en' },
  t: { type: Object, required: true },
  status: { type: String, default: null },
  // RM-330, RM-344: why the last session ended, when it just did.
  signedOut: { type: String, default: null },
})

const said = computed(() => props.t.signed_out ?? {})

/*
 * RM-330: signing out on purpose is confirmed by a toast that goes away by
 * itself; nothing needs doing about it. RM-344: being signed out by a limit
 * is something the person did not choose, so it is a message they close.
 */
const toast = ref(props.signedOut === 'choice')
const notice = ref(['idle', 'absolute', 'ended'].includes(props.signedOut))

const form = useForm({ email: '', password: '' })

function submit() {
  form.post('/login', {
    // A failed attempt must not leave the password in memory or in the field.
    onFinish: () => form.reset('password'),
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
    <link v-if="branding.favicon" head-key="favicon" rel="icon" :href="branding.favicon" />
  </Head>

  <CredentialFrame
    :title="branding.installation ?? installationName"
    :intro="t.subtitle"
    :branding="branding"
    :installation-name="installationName"
  >
    <PageNotice v-if="status" tone="success">{{ status }}</PageNotice>

    <ToastProvider :duration="6000">
      <Toast v-model:open="toast" data-signed-out-toast>
        <ToastDescription>{{ said.choice }}</ToastDescription>
        <ToastClose :label="said.dismiss" />
      </Toast>
      <ToastViewport :label="said.choice" />
    </ToastProvider>

    <AlertDialog v-model:open="notice">
      <AlertDialogContent data-signed-out-notice>
        <AlertDialogHeader>
          <AlertDialogTitle>{{ said.idle_title }}</AlertDialogTitle>
          <AlertDialogDescription>{{ said[signedOut] }}</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogAction>{{ said.close }}</AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>

    <form
      class="flex flex-col gap-4"
      method="post"
      action="/login"
      novalidate
      @submit.prevent="submit"
    >
      <FormField
        v-model="form.email"
        :label="t.email"
        name="email"
        type="email"
        autocomplete="username"
        required
        autofocus
        :error="form.errors.email"
      />
      <FormField
        v-model="form.password"
        :label="t.password"
        name="password"
        type="password"
        autocomplete="current-password"
        required
        :error="form.errors.password"
      />

      <!--
        🛑 SPEC 8.14.12: the button wears the installation's brand colour
        where it has one, and the kit's where it has none. The browser test
        compares the two (RM-74).
      -->
      <Button
        type="submit"
        class="w-full bg-[var(--docup-color-brand-primary,var(--primary))] text-[var(--docup-color-brand-on-primary,var(--primary-foreground))] hover:bg-[var(--docup-color-brand-primary,var(--primary))] hover:opacity-90"
        :disabled="form.processing"
      >
        {{ t.submit }}
      </Button>
    </form>

    <p class="text-center text-sm">
      <a href="/forgot-password" class="text-primary font-semibold underline underline-offset-4">
        {{ t.forgot }}
      </a>
    </p>

    <template #footer>
      {{ t.locale_label }}: <code class="font-mono">{{ locale }}</code>
    </template>
  </CredentialFrame>
</template>
