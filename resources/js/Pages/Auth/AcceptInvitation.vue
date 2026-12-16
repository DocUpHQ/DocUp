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
import { computed } from 'vue'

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

const themeVariables = computed(() =>
  Object.fromEntries(
    Object.entries(props.branding.tokens ?? {}).map(([name, value]) => [
      `--docup-${name.replaceAll('.', '-')}`,
      String(value),
    ]),
  ),
)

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

  <div
    class="flex min-h-screen items-center justify-center bg-[var(--docup-color-surface-page,#f8fafc)] px-4 dark:bg-slate-950"
    :style="themeVariables"
    data-installation-branding
  >
    <main class="w-full max-w-sm">
      <h1
        class="mb-2 text-center text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50"
      >
        {{ t.title }}
      </h1>
      <p
        class="mb-6 text-center text-sm text-slate-600 dark:text-slate-400"
        data-invitation-summary
      >
        {{
          t.summary
            .replace(':organisation', organisation)
            .replace(':role', role)
            .replace(':email', email)
        }}
      </p>

      <div
        class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900"
      >
        <p
          v-if="form.errors.invitation"
          lang="en"
          class="mb-4 text-sm text-red-700 dark:text-red-400"
          role="alert"
        >
          {{ form.errors.invitation }}
        </p>

        <form v-if="signedInAs" novalidate @submit.prevent="accept">
          <p class="mb-4 text-sm text-slate-700 dark:text-slate-300">
            {{ t.signed_in_as.replace(':email', signedInAs) }}
          </p>
          <button
            type="submit"
            :disabled="form.processing"
            class="w-full rounded-md bg-slate-900 px-3 py-2 font-medium text-white disabled:opacity-60 dark:bg-slate-100 dark:text-slate-900"
          >
            {{ t.accept }}
          </button>
        </form>

        <div v-else-if="hasAccount">
          <p class="mb-4 text-sm text-slate-700 dark:text-slate-300">{{ t.sign_in_first }}</p>
          <form novalidate @submit.prevent="accept">
            <button
              type="submit"
              class="w-full rounded-md bg-slate-900 px-3 py-2 font-medium text-white dark:bg-slate-100 dark:text-slate-900"
            >
              {{ t.sign_in }}
            </button>
          </form>
        </div>

        <form v-else class="space-y-4" novalidate @submit.prevent="accept">
          <div>
            <label
              for="name"
              class="block text-sm font-medium text-slate-700 dark:text-slate-300"
              >{{ t.name }}</label
            >
            <input
              id="name"
              v-model="form.name"
              name="name"
              type="text"
              autocomplete="name"
              required
              :aria-invalid="form.errors.name ? 'true' : undefined"
              class="mt-1 block w-full rounded-md border border-slate-500 px-3 py-2 text-slate-900 shadow-sm dark:border-slate-500 dark:bg-slate-950 dark:text-slate-100"
            />
            <p
              v-if="form.errors.name"
              class="mt-1 text-sm text-red-700 dark:text-red-400"
              role="alert"
            >
              {{ form.errors.name }}
            </p>
          </div>
          <div>
            <label
              for="password"
              class="block text-sm font-medium text-slate-700 dark:text-slate-300"
              >{{ t.password }}</label
            >
            <input
              id="password"
              v-model="form.password"
              name="password"
              type="password"
              autocomplete="new-password"
              required
              :aria-invalid="form.errors.password ? 'true' : undefined"
              class="mt-1 block w-full rounded-md border border-slate-500 px-3 py-2 text-slate-900 shadow-sm dark:border-slate-500 dark:bg-slate-950 dark:text-slate-100"
            />
            <p
              v-if="form.errors.password"
              class="mt-1 text-sm text-red-700 dark:text-red-400"
              role="alert"
            >
              {{ form.errors.password }}
            </p>
          </div>
          <div>
            <label
              for="password_confirmation"
              class="block text-sm font-medium text-slate-700 dark:text-slate-300"
              >{{ t.password_confirmation }}</label
            >
            <input
              id="password_confirmation"
              v-model="form.password_confirmation"
              name="password_confirmation"
              type="password"
              autocomplete="new-password"
              required
              class="mt-1 block w-full rounded-md border border-slate-500 px-3 py-2 text-slate-900 shadow-sm dark:border-slate-500 dark:bg-slate-950 dark:text-slate-100"
            />
          </div>
          <button
            type="submit"
            :disabled="form.processing"
            class="w-full rounded-md bg-slate-900 px-3 py-2 font-medium text-white disabled:opacity-60 dark:bg-slate-100 dark:text-slate-900"
          >
            {{ t.create_and_accept }}
          </button>
        </form>
      </div>
    </main>
  </div>
</template>
