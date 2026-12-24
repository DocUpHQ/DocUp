<script setup>
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
import { Head } from '@inertiajs/vue3'
import ProjectFrame from '@/Components/ProjectFrame.vue'
import ThemeEditor from '@/Components/ThemeEditor.vue'

// SPEC 8.14.6's draft, preview and publish for one project (RM-19, D1-01).
// The editor is shared with the organisation and installation theme pages
// (RM-660); this page adds the project's frame.
defineProps({
  project: { type: Object, required: true },
  nav: { type: Object, required: true },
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
    <title>{{ `${t.title} — ${project.name}` }}</title>
  </Head>

  <ProjectFrame :nav="nav" />

  <ThemeEditor
    :subject="project.name"
    scope="project"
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
