<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { Head } from '@inertiajs/vue3'
import PageNotice from '@/Components/PageNotice.vue'
import { Button } from '@/Components/ui/button'
import CredentialFrame from '@/Layouts/CredentialFrame.vue'

// §8.18.4 (RM-630): an unsubscribe link only shows this page; the button
// posts to the same signed address. A plain form post rather than Inertia's,
// because the endpoint has no session and answers the one-click POST of a
// mailbox provider too.
defineProps({
  installationName: { type: String, required: true },
  branding: { type: Object, default: null },
  action: { type: String, default: '' },
  intro: { type: String, required: true },
  done: { type: Boolean, default: false },
  t: { type: Object, required: true },
})
</script>

<template>
  <Head>
    <title>{{ t.title }}</title>
  </Head>

  <CredentialFrame :title="t.title" :installation-name="installationName" :branding="branding">
    <PageNotice v-if="done" tone="success" role="status" data-testid="unsubscribed">{{
      intro
    }}</PageNotice>

    <form v-else class="flex flex-col gap-4" method="post" :action="action">
      <p>{{ intro }}</p>
      <Button type="submit" class="w-full">{{ t.submit }}</Button>
    </form>
  </CredentialFrame>
</template>
