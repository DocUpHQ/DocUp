<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  §9.5.1 (WCAG 2.4.5, RM-281): the way between a project's pages, and back.
  App\Projects\ProjectNavigation decides the list; this draws it.

  🛑 Placed before <main> on every page, so the main landmark is the way past
  it (WCAG 2.4.1).

  Some of these pages exist because the specification asks for them in the
  product and not only the manual: the search engine's limits (§8.16.2), the
  policy simulator (§8.12.25), and the analytics switch, which a project
  administrator has to be able to find to meet §8.17.1.
-->
<script setup>
defineProps({ nav: { type: Object, required: true } })
</script>

<template>
  <nav
    class="mx-auto flex max-w-5xl flex-wrap gap-x-4 gap-y-2 px-8 pt-6 text-sm"
    :aria-label="nav.label"
  >
    <a
      v-for="item in nav.items"
      :key="item.key"
      :href="item.href"
      :aria-current="item.current ? 'page' : undefined"
      :class="item.current ? 'font-semibold text-gray-900' : 'text-blue-700 underline'"
      :data-testid="`nav-${item.key}`"
      >{{ item.label }}</a
    >
  </nav>
</template>
