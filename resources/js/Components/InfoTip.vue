<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  An "ⓘ" beside a label, with a short explanation in the kit's tooltip
  (RM-345). It opens on hover and on keyboard focus.

  🛑 The explanation is also in the page as visually hidden text that the
  button names as its description, so a screen reader reads it whether or
  not the tooltip is showing, and nothing depends on a pointer.
-->
<script setup>
import { Info } from '@lucide/vue'
import { useId } from 'vue'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/Components/ui/tooltip'

defineProps({
  // The button's name, such as "About Minimum access".
  label: { type: String, required: true },
  text: { type: String, required: true },
})

const describedBy = useId()
</script>

<template>
  <TooltipProvider :delay-duration="150">
    <Tooltip>
      <TooltipTrigger as-child>
        <button
          type="button"
          class="text-muted-foreground hover:text-foreground focus-visible:ring-ring inline-flex size-6 shrink-0 items-center justify-center rounded-full align-middle focus-visible:ring-2 focus-visible:outline-none"
          :aria-label="label"
          :aria-describedby="describedBy"
          data-info-tip
        >
          <Info class="size-4" aria-hidden="true" />
        </button>
      </TooltipTrigger>
      <TooltipContent class="max-w-xs text-left text-sm" aria-hidden="true">
        {{ text }}
      </TooltipContent>
    </Tooltip>
  </TooltipProvider>
  <span :id="describedBy" class="sr-only">{{ text }}</span>
</template>
