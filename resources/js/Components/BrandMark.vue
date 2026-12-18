<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  DocUp's logo or symbol, from the brand files themselves (BRAND.md,
  resources/brand/). They are images of those files and not paths redrawn
  here, so the mark on the dashboard cannot drift from the brand's.

  Each has a light and a dark drawing. Both are in the page and one is
  hidden, by the same `dark:` rule the rest of the dashboard follows, so the
  mark changes with the scheme and no script chooses it. A hidden image is not
  announced, so the name is heard once.
-->
<script setup>
import logo from '../../brand/docup-logo.svg'
import logoDark from '../../brand/docup-logo-dark.svg'
import symbol from '../../brand/docup-symbol.svg'
import symbolDark from '../../brand/docup-symbol-dark.svg'

defineProps({
  // `logo`: the symbol and the word, never under 120px wide (BRAND.md).
  // `symbol`: the symbol alone, for the collapsed sidebar.
  variant: { type: String, default: 'logo' },
  // `lg` draws the symbol at 48px, above a sign-in card's heading.
  size: { type: String, default: 'md' },
})

// The product's name: a proper noun, the same in every language, so it is
// not in a message file.
const NAME = 'DocUp'

const SCALES = { md: 1, lg: 1.5 }

const FILES = {
  logo: { light: logo, dark: logoDark, width: 124, height: 36 },
  symbol: { light: symbol, dark: symbolDark, width: 32, height: 32 },
}
</script>

<template>
  <span class="inline-flex shrink-0" :data-brand-mark="variant">
    <img
      :src="FILES[variant].light"
      :alt="NAME"
      :width="FILES[variant].width * SCALES[size]"
      :height="FILES[variant].height * SCALES[size]"
      class="dark:hidden"
    />
    <img
      :src="FILES[variant].dark"
      :alt="NAME"
      :width="FILES[variant].width * SCALES[size]"
      :height="FILES[variant].height * SCALES[size]"
      class="hidden dark:block"
    />
  </span>
</template>
