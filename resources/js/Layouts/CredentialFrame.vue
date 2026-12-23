<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  The frame of a page somebody reaches before they are signed in (RM-323):
  sign-in, the password reset, the sign-in code, an invitation. One card in
  the middle of the page, from the same kit as the dashboard behind it, so the
  way in looks like the place it leads to.

  🛑 SPEC 8.14.12: a credential-entry page carries INSTALLATION branding only,
  never a project's or an organisation's. `branding` is what
  `CredentialPageBranding` resolved for the installation, and there is no
  other way to theme this frame. A page that passes none wears DocUp's own
  dashboard theme (`kit.css`).

  🛑 The tokens go through `themeVariables`, the one place that knows each
  arrives as a light and dark pair. The invitation page once wrote them
  itself and set every colour to `[object Object]`.
-->
<script setup>
import { computed } from 'vue'
import { themeVariables } from '@/branding.js'
import BrandMark from '@/Components/BrandMark.vue'
import { Card } from '@/Components/ui/card'

const props = defineProps({
  title: { type: String, required: true },
  intro: { type: String, default: undefined },
  branding: { type: Object, default: null },
  installationName: { type: String, default: 'DocUp' },
})

const name = computed(() => props.branding?.installation ?? props.installationName)

// An installation still called this has branded nothing, so DocUp's mark
// stands above the heading.
const unbranded = computed(() => !props.branding?.logo && name.value === 'DocUp')

const variables = computed(() =>
  props.branding ? themeVariables(props.branding.tokens) : undefined,
)
</script>

<template>
  <!--
    The installation's page colour in light, and the kit's own in dark: an
    installation that named only a light surface would otherwise put the
    kit's light text on it. The text above and below the card takes the
    installation's own text colours with its surface, for the same reason: on
    a navy page the kit's near-black heading was 1.07:1 (RM-784, B39-16).
  -->
  <div
    class="dark:text-foreground dark:bg-background flex text-[var(--docup-color-text-primary,var(--foreground))] min-h-svh items-center justify-center bg-[var(--docup-color-surface-page,var(--background))] px-4 py-10"
    :style="variables"
    :data-installation-branding="branding ? '' : undefined"
  >
    <main class="w-full max-w-md">
      <div class="mb-6 flex flex-col items-center text-center">
        <img
          v-if="branding?.logo"
          :src="branding.logo"
          :alt="name"
          class="mb-4 h-10 w-auto"
          data-installation-logo
        />
        <BrandMark v-else-if="unbranded" variant="symbol" size="lg" class="mb-4" data-docup-mark />
        <h1 class="text-2xl leading-tight font-bold break-words">{{ title }}</h1>
        <p
          v-if="intro"
          class="dark:text-muted-foreground mt-1.5 text-[0.9375rem] text-[var(--docup-color-text-secondary,var(--muted-foreground))]"
        >
          {{ intro }}
        </p>
        <slot name="below" />
      </div>

      <Card class="gap-4 p-6">
        <slot />
      </Card>

      <div
        v-if="$slots.footer"
        class="dark:text-muted-foreground mt-6 text-center text-sm text-[var(--docup-color-text-secondary,var(--muted-foreground))]"
      >
        <slot name="footer" />
      </div>
    </main>
  </div>
</template>
