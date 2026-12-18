<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The signed-in person's own account (RM-318, on the kit since RM-323; §17
  P48).

  🛑 The password form posts to Fortify's `PUT /user/password`, whose action
  checks the current password, audits the change and ends the account's other
  sessions (§8.13.3). This page adds no rule of its own. Fortify answers with
  the `updatePassword` error bag, and `status: password-updated` on success.
-->
<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import { ShieldAlert, ShieldCheck } from '@lucide/vue'
import { computed } from 'vue'
import FormField from '@/Components/FormField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import PagePanel from '@/Components/PagePanel.vue'
import StatusLine from '@/Components/StatusLine.vue'
import { Button } from '@/Components/ui/button'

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
  <PageBody width="narrow">
    <PageHeader :title="t.title" :intro="t.intro" />

    <!-- Good news waits its turn: a status, not an alert (WCAG 4.1.3). -->
    <PageNotice v-if="updated" tone="success" data-password-updated>{{
      t.password_updated
    }}</PageNotice>

    <PagePanel :title="t.profile">
      <dl class="grid gap-4 sm:grid-cols-2">
        <div>
          <dt class="text-muted-foreground text-sm">{{ t.name }}</dt>
          <dd class="mt-1 font-medium break-words">{{ account.name }}</dd>
        </div>
        <div>
          <dt class="text-muted-foreground text-sm">{{ t.email }}</dt>
          <dd class="mt-1 font-medium break-all">{{ account.email }}</dd>
        </div>
      </dl>
    </PagePanel>

    <PagePanel :title="t.password" :intro="t.password_intro">
      <form class="grid max-w-md gap-4" data-password-form @submit.prevent="changePassword">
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
          :help="t.password_help"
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
          <Button type="submit" :disabled="password.processing">{{ t.save_password }}</Button>
        </div>
      </form>
    </PagePanel>

    <PagePanel :title="t.two_factor">
      <div class="flex flex-col items-start gap-4">
        <StatusLine
          :tone="two_factor ? 'success' : 'warning'"
          :icon="two_factor ? ShieldCheck : ShieldAlert"
          data-two-factor-state
        >
          {{ two_factor ? t.two_factor_on : t.two_factor_off }}
        </StatusLine>
        <Button as-child variant="outline">
          <Link href="/account/two-factor">{{
            two_factor ? t.two_factor_manage : t.two_factor_enable
          }}</Link>
        </Button>
      </div>
    </PagePanel>
  </PageBody>
</template>
