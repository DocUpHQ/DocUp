<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  A help button that opens the kit's dialog with an explanation in it
  (RM-342, RM-343). The button carries words as well as the icon, so it says
  what it opens before anyone presses it, and the dialog is the kit's, so it
  holds the keyboard and gives focus back to the button when it closes.
-->
<script setup>
import { CircleHelp } from '@lucide/vue'
import { Button } from '@/Components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/Components/ui/dialog'

defineProps({
  // The button's words. `ariaLabel` replaces them for a screen reader when
  // the button sits beside something it needs naming for.
  label: { type: String, required: true },
  ariaLabel: { type: String, default: undefined },
  title: { type: String, required: true },
  intro: { type: String, default: undefined },
  closeLabel: { type: String, required: true },
  // `link`: drawn as underlined text, for use inside a sentence or a badge.
  variant: { type: String, default: 'ghost' },
})
</script>

<template>
  <Dialog>
    <DialogTrigger as-child>
      <Button
        type="button"
        :variant="variant"
        size="sm"
        :aria-label="ariaLabel"
        :class="
          variant === 'link'
            ? 'h-auto min-h-6 gap-1 px-0 py-0 whitespace-normal has-[>svg]:px-0'
            : 'text-muted-foreground h-auto min-h-9 gap-1.5 whitespace-normal'
        "
        data-help-open
      >
        <CircleHelp class="size-4" aria-hidden="true" />
        {{ label }}
      </Button>
    </DialogTrigger>
    <DialogContent :close-label="closeLabel" class="sm:max-w-xl" data-help-dialog>
      <DialogHeader>
        <DialogTitle>{{ title }}</DialogTitle>
        <DialogDescription v-if="intro">{{ intro }}</DialogDescription>
      </DialogHeader>
      <slot />
    </DialogContent>
  </Dialog>
</template>
