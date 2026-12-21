<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  SPEC 8.24.11's consent screen (RM-362). It names the application and the
  host its identifier is on, where the answer is sent, the organisation, what
  the application may read and for how long, and that what it reads leaves
  DocUp for the application's own service.

  🛑 The host stands beside the name, with the same weight. An application
  chooses its name; it cannot choose the host its identity is published on.

  🛑 A plain form post, not an Inertia visit: the answer is a redirect to the
  application, which an XHR cannot follow. The CSRF token is the session's.

  🛑 Two buttons of one size, the refusal first, and nothing focused: a
  reader who presses Enter agrees to nothing.
-->
<script setup>
import { Head } from '@inertiajs/vue3'
import PageNotice from '@/Components/PageNotice.vue'
import { Button } from '@/Components/ui/button'
import CredentialFrame from '@/Layouts/CredentialFrame.vue'
import { fill } from '@/messages.js'

const props = defineProps({
  client: { type: String, required: true },
  // Null for an application an administrator registered.
  host: { type: String, default: null },
  redirectHost: { type: String, required: true },
  // Whether that is the loopback interface: an application on the reader's own device.
  onDevice: { type: Boolean, default: false },
  organisation: { type: String, required: true },
  // { unit: 'days' | 'hours', count }
  lasts: { type: Object, required: true },
  csrfToken: { type: String, required: true },
  branding: { type: Object, default: null },
  t: { type: Object, required: true },
})

const facts = [
  { key: 'client', label: props.t.client, value: props.client },
  { key: 'host', label: props.t.host, value: props.host ?? props.t.registered },
  {
    key: 'redirect',
    label: props.t.redirect,
    value: props.onDevice
      ? fill(props.t.redirect_device, { host: props.redirectHost })
      : props.redirectHost,
  },
  { key: 'organisation', label: props.t.organisation, value: props.organisation },
  { key: 'reads', label: props.t.reads, value: props.t.reads_value },
  {
    key: 'lasts',
    label: props.t.lasts,
    value: fill(props.t[props.lasts.unit], { count: props.lasts.count }),
  },
]

const sent = fill(props.host ? props.t.sent : props.t.sent_registered, {
  client: props.client,
  host: props.host ?? '',
})
</script>

<template>
  <Head>
    <title>{{ t.title }}</title>
  </Head>
  <CredentialFrame
    :title="t.title"
    :intro="fill(t.intro, { client, organisation })"
    :branding="branding"
  >
    <dl class="flex flex-col gap-4" data-testid="consent-facts">
      <div v-for="fact in facts" :key="fact.key" :data-fact="fact.key">
        <dt class="text-muted-foreground text-sm">{{ fact.label }}</dt>
        <dd class="mt-0.5 font-medium break-words">{{ fact.value }}</dd>
      </div>
    </dl>

    <PageNotice
      tone="warning"
      role="note"
      :title="t.sent_title"
      class="mt-6"
      data-testid="consent-sent"
    >
      {{ sent }}
    </PageNotice>

    <form
      method="post"
      action="/oauth/authorize/consent"
      class="mt-6 grid gap-3 sm:grid-cols-2"
      data-testid="consent-form"
    >
      <input type="hidden" name="_token" :value="csrfToken" />
      <Button type="submit" name="decision" value="refuse" variant="outline">{{ t.refuse }}</Button>
      <Button type="submit" name="decision" value="allow">{{ t.allow }}</Button>
    </form>
  </CredentialFrame>
</template>
