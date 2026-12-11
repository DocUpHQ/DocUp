<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The dashboard sign-in page. It posts to Fortify's `POST /login`, which owns
  the password check, the throttle and the hand-off to the TOTP challenge.

  🛑 RM-21 (D1-09). Until Phase 42 this was the Phase 01 stub: `@submit.prevent`,
  a permanently disabled button and inputs with no names, so password sign-in
  could not be completed from the shipped page.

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
import { computed } from 'vue'

const props = defineProps({
    installationName: { type: String, default: 'DocUp' },
    branding: { type: Object, required: true },
    locale: { type: String, default: 'en' },
    t: { type: Object, required: true },
    status: { type: String, default: null },
})

const form = useForm({ email: '', password: '' })

// The installation theme's tokens as custom properties, named after the
// registry key (`color.brand.primary` → `--docup-color-brand-primary`). Vue
// sets them through the CSSOM, which the dashboard's CSP permits; a style
// attribute in markup would need 'unsafe-inline'.
const themeVariables = computed(() =>
    Object.fromEntries(
        Object.entries(props.branding.tokens ?? {}).map(([name, value]) => [
            `--docup-${name.replaceAll('.', '-')}`,
            String(value),
        ]),
    ),
)

function submit() {
    form.post('/login', {
        // A failed attempt must not leave the password in memory or in the field.
        onFinish: () => form.reset('password'),
    })
}
</script>

<template>
    <Head :title="t.title">
        <link v-if="branding.stylesheet" head-key="installation-theme" rel="stylesheet" :href="branding.stylesheet" />
        <link v-if="branding.favicon" head-key="favicon" rel="icon" :href="branding.favicon" />
    </Head>

    <div
        class="flex min-h-screen items-center justify-center bg-[var(--docup-color-surface-page,#f8fafc)] px-4 dark:bg-slate-950"
        :style="themeVariables"
        data-installation-branding
    >
        <main class="w-full max-w-sm">
            <div class="mb-8 text-center">
                <img
                    v-if="branding.logo"
                    :src="branding.logo"
                    :alt="branding.installation ?? installationName"
                    class="mx-auto mb-4 h-10 w-auto"
                    data-installation-logo
                />
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
                    {{ branding.installation ?? installationName }}
                </h1>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                    {{ t.subtitle }}
                </p>
            </div>

            <div
                class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900"
            >
                <p v-if="status" class="mb-4 text-sm text-green-700 dark:text-green-400" role="status">
                    {{ status }}
                </p>

                <form class="space-y-4" method="post" action="/login" novalidate @submit.prevent="submit">
                    <div>
                        <label
                            for="email"
                            class="block text-sm font-medium text-slate-700 dark:text-slate-300"
                        >
                            {{ t.email }}
                        </label>
                        <input
                            id="email"
                            v-model="form.email"
                            name="email"
                            type="email"
                            autocomplete="username"
                            required
                            autofocus
                            :aria-invalid="form.errors.email ? 'true' : undefined"
                            :aria-describedby="form.errors.email ? 'email-error' : undefined"
                            class="mt-1 block w-full rounded-md border border-slate-300 px-3 py-2 text-slate-900 shadow-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100"
                        />
                        <p v-if="form.errors.email" id="email-error" class="mt-1 text-sm text-red-700 dark:text-red-400" role="alert">
                            {{ form.errors.email }}
                        </p>
                    </div>

                    <div>
                        <label
                            for="password"
                            class="block text-sm font-medium text-slate-700 dark:text-slate-300"
                        >
                            {{ t.password }}
                        </label>
                        <input
                            id="password"
                            v-model="form.password"
                            name="password"
                            type="password"
                            autocomplete="current-password"
                            required
                            :aria-invalid="form.errors.password ? 'true' : undefined"
                            :aria-describedby="form.errors.password ? 'password-error' : undefined"
                            class="mt-1 block w-full rounded-md border border-slate-300 px-3 py-2 text-slate-900 shadow-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100"
                        />
                        <p v-if="form.errors.password" id="password-error" class="mt-1 text-sm text-red-700 dark:text-red-400" role="alert">
                            {{ form.errors.password }}
                        </p>
                    </div>

                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="w-full rounded-md bg-[var(--docup-color-brand-primary,#2563eb)] px-3 py-2 text-sm font-semibold text-[var(--docup-color-brand-on-primary,#ffffff)] shadow-sm disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        {{ t.submit }}
                    </button>
                </form>

                <p class="mt-4 text-center text-sm">
                    <a href="/forgot-password" class="text-slate-600 underline hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-200">
                        {{ t.forgot }}
                    </a>
                </p>
            </div>

            <p class="mt-6 text-center text-xs text-slate-400 dark:text-slate-500">
                {{ t.locale_label }}: <code>{{ locale }}</code>
            </p>
        </main>
    </div>
</template>
