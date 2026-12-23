<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import LabelledField from '@/Components/LabelledField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PageBody from '@/Components/PageBody.vue'
import PageHeader from '@/Components/PageHeader.vue'
import { Button } from '@/Components/ui/button'
import { Card } from '@/Components/ui/card'
import { Input } from '@/Components/ui/input'

defineProps({
  // Whether SPEC 8.13.4 obliges this person, as opposed to their enrolling by
  // choice. The page says so, because being held out of your own dashboard
  // with no stated reason is how a person ends up asking an administrator a
  // question the installation could have answered.
  required: { type: Boolean, default: false },
  enrolled: { type: Boolean, default: false },
  // §9.5.2: every string on the page, from lang/<locale>/auth.php (RM-71).
  t: { type: Object, required: true },

  // SPEC 12.1's role names — only the ones that oblige enrolment. Listing all
  // of them would invite the reader to work out which, and they would guess
  // wrong.
  because: { type: Array, default: () => [] },
  installationWide: { type: Boolean, default: false },
})

// 🛑 Nothing here generates a secret. Fortify's own endpoints do all of it;
// this page posts to them. The secret generation, the window tolerance, the
// recovery codes and the challenge throttle are a security surface with
// known-good answers, and re-implementing any of them here would be the second
// implementation of the part nobody should write twice.
const qr = ref('')
const secret = ref('')
const recovery = ref([])
const code = ref('')
const error = ref('')
const working = ref(false)

async function begin() {
  working.value = true
  error.value = ''

  try {
    // Fortify's `two-factor.enable`. `confirm => true` in config/fortify.php
    // means this issues a secret and does NOT count as enrolment until a code
    // has been verified below — so somebody who closes the tab here is not
    // locked out with a secret no authenticator holds.
    await send('/user/two-factor-authentication', 'POST')

    const [qrResponse, secretResponse] = await Promise.all([
      send('/user/two-factor-qr-code'),
      send('/user/two-factor-secret-key'),
    ])

    qr.value = (await qrResponse.json()).svg
    secret.value = (await secretResponse.json()).secretKey
  } catch (e) {
    error.value = e.message
  } finally {
    working.value = false
  }
}

async function confirm() {
  working.value = true
  error.value = ''

  try {
    // 🛑 The codes first. If they could not be read after the second step was
    // on, the person would have none, and a page that says it is all done.
    const codes = await (await send('/user/two-factor-recovery-codes')).json()

    await send('/user/confirmed-two-factor-authentication', 'POST', { code: code.value })

    recovery.value = codes
  } catch (e) {
    error.value = e.message
  } finally {
    working.value = false
  }
}

async function send(url, method = 'GET', body = undefined) {
  const response = await fetch(url, {
    method,
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      // The session cookie carries the CSRF token; Laravel's `web` group reads
      // this header for an XHR.
      'X-XSRF-TOKEN': decodeURIComponent(
        (document.cookie.match(/XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '',
      ),
    },
    body: body ? JSON.stringify(body) : undefined,
  })

  if (!response.ok) {
    const payload = await response.json().catch(() => ({}))

    // The five minutes since the last confirmation ran out while this page was
    // open. Coming back to it asks for the password, and then returns here.
    if (response.status === 423) router.visit('/account/two-factor')

    // 🛑 Fortify's own message, not one of ours. It distinguishes a wrong code
    // from an expired window from a rate limit, and paraphrasing it would lose
    // the distinction the person needs.
    throw new Error(payload.message ?? `Could not complete that step (${response.status}).`)
  }

  return response
}

function done() {
  router.visit('/dashboard', { replace: true })
}
</script>

<template>
  <Head :title="t.title" />

  <PageBody width="narrow">
    <PageHeader :title="t.title" :intro="required ? undefined : t.optional" />

    <PageNotice v-if="required" tone="warning" role="note">
      <!-- SPEC 8.13.4: "required above `project_writer`" — so the reason is
           knowable, and printing it saves one support conversation per person. -->
      {{ t.required_because }}
      <strong>{{ because.join(', ') || t.an_administrative_role }}</strong>.
      {{ installationWide ? t.required_installation : t.required_organisation }}
      {{ t.blocked_until_done }}
    </PageNotice>

    <PageNotice v-if="enrolled" tone="success" role="note" data-testid="already-enrolled">
      {{ t.already_enrolled }}
    </PageNotice>

    <Card v-if="!enrolled" class="gap-4 p-5">
      <Button v-if="!qr" type="button" :disabled="working" data-testid="begin" @click="begin">
        {{ t.start }}
      </Button>

      <div v-else-if="!recovery.length" class="flex flex-col items-start gap-4">
        <p class="text-sm">{{ t.scan }}</p>
        <!--
          Fortify renders the SVG server-side; it carries no script. On white
          in both schemes: an authenticator reads dark squares on a light
          ground, and a code drawn on the dark card does not scan.
        -->
        <!-- eslint-disable-next-line vue/no-v-html -->
        <div class="rounded-md border bg-white p-4" v-html="qr" />
        <p class="text-muted-foreground text-sm">
          {{ t.manual_key }}
          <code class="text-foreground font-mono break-all">{{ secret }}</code>
        </p>

        <form class="flex flex-wrap items-end gap-3" @submit.prevent="confirm">
          <LabelledField v-slot="{ field }" :label="t.code" class="w-40">
            <Input
              v-bind="field"
              v-model="code"
              class="font-mono"
              inputmode="numeric"
              autocomplete="one-time-code"
              name="code"
            />
          </LabelledField>
          <Button type="submit" :disabled="working || !code" data-testid="confirm">
            {{ t.confirm }}
          </Button>
        </form>
      </div>

      <div v-else class="flex flex-col items-start gap-4" data-testid="recovery-codes">
        <PageNotice tone="success">{{ t.enabled }}</PageNotice>
        <!-- 🛑 Shown once, and said to be shown once. A person who closes this
             without saving them has one route back in: an operator clearing
             the columns. -->
        <p class="text-sm">{{ t.save_codes }}</p>
        <ul class="bg-muted grid w-full grid-cols-2 gap-1.5 rounded-md p-4 font-mono text-sm">
          <li v-for="entry in recovery" :key="entry" class="break-all">{{ entry }}</li>
        </ul>
        <Button type="button" data-testid="done" @click="done">{{ t.continue }}</Button>
      </div>
    </Card>

    <PageNotice v-if="error" tone="danger" role="alert" data-testid="error">{{ error }}</PageNotice>
  </PageBody>
</template>
