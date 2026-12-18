<!--
  SPDX-FileCopyrightText: 2023 unovue
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: MIT AND Apache-2.0

  From shadcn-vue, changed for DocUp. The licence is in ../LICENSE.
-->
<script setup>
import { cn } from 'cn'

/*
 * DocUp's change to the kit's table: the container is a named region that
 * takes focus. On a narrow screen a wide table scrolls by itself and the page
 * round it does not (WCAG 1.4.10), and a person on a keyboard can scroll it
 * only if it can be focused, which then needs a name (WCAG 2.1.1, 4.1.2).
 */
/*
 * A page writes plain `<thead>`, `<tr>`, `<th>` and `<td>` inside this, and
 * the rows are styled from here: one place decides how every table in the
 * dashboard looks, and a page cannot give its own table different padding.
 *
 * A header cell does not wrap, so a column keeps its name on one line; a body
 * cell does, so a long value grows the row and not the page.
 */
const ROWS = [
  'w-full caption-bottom text-left text-sm',
  '[&_tr]:border-b [&_tbody_tr:last-child]:border-0 [&_tbody_tr:hover]:bg-muted/50',
  '[&_thead_th]:bg-background [&_thead_th]:text-muted-foreground [&_thead_th]:h-10 [&_thead_th]:px-4 [&_thead_th]:text-xs [&_thead_th]:font-semibold [&_thead_th]:whitespace-nowrap',
  '[&_td]:px-4 [&_td]:py-3 [&_td]:align-middle [&_tbody_th]:px-4 [&_tbody_th]:py-3 [&_tbody_th]:align-middle [&_tbody_th]:font-medium',
].join(' ')

const props = defineProps({
  label: { type: String, required: true },
  class: {
    type: [Boolean, null, String, Object, Array],
    required: false,
    skipCheck: true,
  },
})
</script>

<template>
  <div
    data-slot="table-container"
    role="region"
    tabindex="0"
    :aria-label="label"
    class="relative w-full overflow-x-auto focus-visible:outline-ring focus-visible:outline-solid focus-visible:outline-2 focus-visible:-outline-offset-2"
  >
    <table data-slot="table" :class="cn(ROWS, props.class)">
      <slot />
    </table>
  </div>
</template>
