<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  §9.5.1 (WCAG 3.3.4, RM-281): a button for something that cannot be undone.
  It asks first, and acts only on the second press.

  The dialog is the kit's alert dialog (RM-323), which holds focus while it is
  open, closes on Escape, and gives focus back to the button. Unlike an
  ordinary dialog it does not close on a click outside it: a question about
  something irreversible is answered, not dismissed by accident. Focus lands
  on Cancel, so a second Enter cancels.
-->
<script setup>
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
  AlertDialogTrigger,
} from '@/Components/ui/alert-dialog'
import { Button, buttonVariants } from '@/Components/ui/button'

defineOptions({ inheritAttrs: false })

defineProps({
  label: { type: String, required: true },
  question: { type: String, required: true },
  cancel: { type: String, required: true },
  // How the button looks before it is pressed. What it does is destructive
  // whatever it looks like, so the dialog's own button is always red.
  variant: { type: String, default: 'outline' },
  size: { type: String, default: 'sm' },
})

const emit = defineEmits(['confirm'])
</script>

<template>
  <AlertDialog>
    <AlertDialogTrigger as-child>
      <Button type="button" :variant="variant" :size="size" v-bind="$attrs">{{ label }}</Button>
    </AlertDialogTrigger>
    <AlertDialogContent>
      <AlertDialogHeader>
        <AlertDialogTitle>{{ label }}</AlertDialogTitle>
        <AlertDialogDescription>{{ question }}</AlertDialogDescription>
      </AlertDialogHeader>
      <AlertDialogFooter>
        <AlertDialogCancel>{{ cancel }}</AlertDialogCancel>
        <AlertDialogAction
          :class="buttonVariants({ variant: 'destructive' })"
          data-testid="confirm"
          @click="emit('confirm')"
        >
          {{ label }}
        </AlertDialogAction>
      </AlertDialogFooter>
    </AlertDialogContent>
  </AlertDialog>
</template>
