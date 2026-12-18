<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The signed-in person's own account (RM-318, §17 P48).

  🛑 The password form posts to Fortify's `PUT /user/password`, whose action
  checks the current password, audits the change and ends the account's other
  sessions (§8.13.3). This page adds no rule of its own. Fortify answers with
  the `updatePassword` error bag, and `status: password-updated` on success.
-->
<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import FormField from '../../Components/FormField.vue'

defineProps({
  account: { type: Object, required: true },
  two_factor: { type: Boolean, required: true },
  t: { type: Object, required: true },
})

const page = usePage()
const updated = computed(() => page.props.status === 'password-updated')

const password = useForm({
  current_password: '',
  password: '',
  password_confirmation: '',
})

function changePassword() {
  password.put('/user/password', {
    errorBag: 'updatePassword',
    preserveScroll: true,
    onSuccess: () => password.reset(),
    onError: () => password.reset('password', 'password_confirmation'),
  })
}
</script>

<template>
  <Head :title="t.title" />

  <main class="mx-auto max-w-4xl px-4 py-8 sm:px-6 lg:px-8">
    <h1 class="text-3xl font-semibold tracking-tight">{{ t.title }}</h1>
    <p class="mt-2 text-slate-600">{{ t.intro }}</p>

    <p
      v-if="updated"
      role="status"
      class="mt-6 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-900"
    >
      {{ t.password_updated }}
    </p>

    <section
      class="mt-6 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm"
      aria-labelledby="profile"
    >
      <h2 id="profile" class="text-lg font-semibold">{{ t.profile }}</h2>
      <dl class="mt-4 grid gap-4 sm:grid-cols-2">
        <div>
          <dt class="text-sm text-slate-600">{{ t.name }}</dt>
          <dd class="mt-1 font-medium">{{ account.name }}</dd>
        </div>
        <div>
          <dt class="text-sm text-slate-600">{{ t.email }}</dt>
          <dd class="mt-1 font-medium">{{ account.email }}</dd>
        </div>
      </dl>
    </section>

    <section
      class="mt-6 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm"
      aria-labelledby="password"
    >
      <h2 id="password" class="text-lg font-semibold">{{ t.password }}</h2>
      <p class="mt-1 text-sm text-slate-600">{{ t.password_intro }}</p>

      <form class="mt-5 grid max-w-md gap-4" data-password-form @submit.prevent="changePassword">
        <FormField
          v-model="password.current_password"
          :label="t.current_password"
          name="current_password"
          type="password"
          autocomplete="current-password"
          required
          :error="password.errors.current_password"
        />
        <FormField
          v-model="password.password"
          :label="t.new_password"
          name="password"
          type="password"
          autocomplete="new-password"
          required
          :error="password.errors.password"
        />
        <FormField
          v-model="password.password_confirmation"
          :label="t.confirm_password"
          name="password_confirmation"
          type="password"
          autocomplete="new-password"
          required
          :error="password.errors.password_confirmation"
        />
        <div>
          <button
            type="submit"
            :disabled="password.processing"
            class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-blue-800 disabled:opacity-60"
          >
            {{ t.save_password }}
          </button>
        </div>
      </form>
    </section>

    <section
      class="mt-6 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm"
      aria-labelledby="two-factor"
    >
      <h2 id="two-factor" class="text-lg font-semibold">{{ t.two_factor }}</h2>
      <p class="mt-1 text-sm text-slate-700" data-two-factor-state>
        {{ two_factor ? t.two_factor_on : t.two_factor_off }}
      </p>
      <Link
        href="/account/two-factor"
        class="mt-4 inline-block rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold hover:bg-slate-50"
      >
        {{ two_factor ? t.two_factor_manage : t.two_factor_enable }}
      </Link>
    </section>
  </main>
</template>
