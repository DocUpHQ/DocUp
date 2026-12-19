<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  A link that leaves the dashboard, to the published documentation or
  anywhere else (RM-347). It opens in a new tab, so the dashboard page the
  person was working on stays where it was, and it says so twice: an icon for
  the eye and words for a screen reader (WCAG 3.2.5's advice on new windows).

  🛑 `rel="noopener noreferrer"`: the page opened must not reach back into the
  dashboard through `window.opener`, and is not told which dashboard page
  linked to it.
-->
<script setup>
import { usePage } from '@inertiajs/vue3'
import { ExternalLink } from '@lucide/vue'
import { computed } from 'vue'

const props = defineProps({
  href: { type: String, required: true },
  // Replaces the link's words for a screen reader; "opens in a new tab" is added.
  ariaLabel: { type: String, default: undefined },
})

// §9.5.2: from the shell's message group, which every signed-in page carries.
const newTab = computed(() => usePage()?.props?.shell?.t?.new_tab ?? 'opens in a new tab')
const label = computed(() => (props.ariaLabel ? `${props.ariaLabel} (${newTab.value})` : undefined))
</script>

<template>
  <a
    :href="href"
    target="_blank"
    rel="noopener noreferrer"
    :aria-label="label"
    class="text-primary inline-flex items-baseline gap-1 underline-offset-4 hover:underline"
    data-external-link
    ><slot /><ExternalLink class="size-3.5 shrink-0 self-center" aria-hidden="true" /><span
      v-if="!label"
      class="sr-only"
      >({{ newTab }})</span
    ></a
  >
</template>
