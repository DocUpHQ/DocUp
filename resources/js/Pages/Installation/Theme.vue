<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { Head } from '@inertiajs/vue3'
import ThemeEditor from '@/Components/ThemeEditor.vue'

// SPEC 8.14.1's installation rung (RM-660): the shared theme editor, at this rung.
defineProps({
  revisions: { type: Array, default: () => [] },
  revisions_total: { type: Number, default: 0 },
  live_tokens: { type: Object, default: () => ({}) },
  token_names: { type: Array, default: () => [] },
  versions: { type: Array, default: () => [] },
  asset_kinds: { type: Array, default: () => [] },
  assets: { type: Array, default: () => [] },
  preview: { type: Object, default: null },
  status: { type: String, default: null },
  t: { type: Object, required: true },
})
</script>

<template>
  <Head>
    <title>{{ `${t.title} — ${t.installation_subject}` }}</title>
  </Head>

  <ThemeEditor
    :subject="t.installation_subject"
    scope="installation"
    :revisions="revisions"
    :revisions_total="revisions_total"
    :live_tokens="live_tokens"
    :token_names="token_names"
    :versions="versions"
    :asset_kinds="asset_kinds"
    :assets="assets"
    :preview="preview"
    :status="status"
    :t="t"
  />
</template>
