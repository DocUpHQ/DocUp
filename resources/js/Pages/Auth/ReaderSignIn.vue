<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import FormField from '@/Components/FormField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import { Button } from '@/Components/ui/button'
import CredentialFrame from '@/Layouts/CredentialFrame.vue'
//
// §8.12.16's reader credential page, for the `ldap` driver.
//
// 🛑 INSTALLATION BRANDING ONLY. §8.14.12: "Pages that accept credentials
// MUST carry no project or organisation branding. All authentication MUST
// redirect to the dashboard host with installation branding only, so a
// tenant-controlled domain can never present a DocUp-styled login form."
// `branding` is CredentialPageBranding's, which reads the installation theme
// and nothing else; `label` and `hint` are the operator's. RM-698: the page
// used to ignore `branding` and hand-roll its own fields, which failed
// contrast in dark mode; it is built on CredentialFrame and FormField now,
// like the dashboard's own sign-in.
//
// 🛑 The form carries NO domain, challenge or return path. Those live in the
// server-side session — see LdapSignInController — so the only reader-chosen
// values posted with a password are the username and the password. A hidden
// field naming the domain would be a reader-chosen answer to "which directory
// does this password go to".
//
// 🛑 One message for every failure. `failed` is a single sentence whether the
// password was wrong, the username unknown, the directory down or the client
// locked out: anything more specific would enumerate the operator's employee
// directory to anyone who can reach this page.
//
// RM-51 (C-05): the same page serves the `password` driver, which
// asks for a password and nothing else. `action` and `askUsername` are the
// only differences, and both are set by the server, never by the reader.
defineProps({
  installationName: { type: String, default: '' },
  branding: { type: Object, default: null },
  // The binding's own label, which §8.12.4 makes installation-scoped. Empty
  // for `password`, whose binding is usually project-scoped and whose label
  // would therefore name the project by another route (§8.14.12).
  label: { type: String, required: true },
  // The `password` binding's optional hint, the one thing its operator chose
  // to tell readers here.
  hint: { type: String, default: '' },
  action: { type: String, default: '/_/auth/ldap' },
  askUsername: { type: Boolean, default: true },
  failed: { type: Boolean, default: false },
  csrfToken: { type: String, required: true },
  t: { type: Object, required: true },
})

// Held only so FormField has a model: the form posts natively, by `name`.
const username = ref('')
const password = ref('')
</script>

<template>
  <Head>
    <title>{{ t.title }}</title>
    <link
      v-if="branding?.stylesheet"
      head-key="installation-theme"
      rel="stylesheet"
      :href="branding.stylesheet"
    />
    <link v-if="branding?.favicon" head-key="favicon" rel="icon" :href="branding.favicon" />
  </Head>

  <CredentialFrame
    :title="t.title"
    :intro="t.intro.replace(':directory', label)"
    :branding="branding"
    :installation-name="installationName || 'DocUp'"
  >
    <p v-if="hint" class="text-muted-foreground text-sm" data-testid="hint">{{ hint }}</p>

    <!--
      🛑 `role="alert"`: the banner is present from first paint on a failed
      attempt, so a live region would announce nothing. A reader using a
      screen reader is the one most likely to have mistyped.
    -->
    <PageNotice v-if="failed" tone="danger" role="alert">{{ t.failed }}</PageNotice>

    <!--
      A plain form POST rather than an Inertia visit, deliberately: the
      successful response is a 302 to another origin's handoff URL, which
      Inertia's XHR cannot follow. The CSRF token is the one the `web` group
      put in the session.
    -->
    <form class="flex flex-col gap-4" method="post" :action="action">
      <input type="hidden" name="_token" :value="csrfToken" />

      <FormField
        v-if="askUsername"
        v-model="username"
        :label="t.username"
        name="username"
        autocomplete="username"
        required
        autofocus
        maxlength="256"
      />

      <FormField
        v-model="password"
        :label="t.password"
        name="password"
        type="password"
        autocomplete="current-password"
        :autofocus="!askUsername"
        required
      />

      <Button type="submit" class="w-full">{{ t.submit }}</Button>
    </form>
  </CredentialFrame>
</template>
