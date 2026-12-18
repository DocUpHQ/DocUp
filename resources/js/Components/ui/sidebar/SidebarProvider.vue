<!--
  SPDX-FileCopyrightText: 2023 unovue
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: MIT AND Apache-2.0

  From shadcn-vue, changed for DocUp. The licence is in ../LICENSE.
-->
<script setup>
import { useEventListener, useMediaQuery, useVModel } from '@vueuse/core'
import { cn } from 'cn'
import { TooltipProvider } from 'reka-ui'
import { computed, ref } from 'vue'
import {
  provideSidebarContext,
  SIDEBAR_KEYBOARD_SHORTCUT,
  SIDEBAR_MOBILE_BREAKPOINT,
  SIDEBAR_STORAGE_KEY,
  SIDEBAR_WIDTH,
  SIDEBAR_WIDTH_ICON,
} from './utils'

/*
 * 🛑 DocUp's change to the kit: the choice is kept in localStorage, not in a
 * cookie. The kit wrote `sidebar_state` with `document.cookie`, which the
 * browser would then send to the server on every dashboard request. The
 * server has no use for it, and the dashboard's cookies are its session's
 * and nothing else (§8.13.3).
 */
defineOptions({ inheritAttrs: false })

function stored() {
  try {
    return window.localStorage.getItem(SIDEBAR_STORAGE_KEY) !== '1'
  } catch {
    // Private browsing refuses storage; the sidebar starts open.
    return true
  }
}

const props = defineProps({
  defaultOpen: { type: Boolean, required: false, default: undefined },
  open: { type: Boolean, required: false, default: undefined },
  class: {
    type: [Boolean, null, String, Object, Array],
    required: false,
    skipCheck: true,
  },
})

const emits = defineEmits(['update:open'])

const isMobile = useMediaQuery(`(max-width: ${SIDEBAR_MOBILE_BREAKPOINT - 1}px)`)
const openMobile = ref(false)

const open = useVModel(props, 'open', emits, {
  defaultValue: props.defaultOpen ?? stored(),
  passive: props.open === undefined,
})

function setOpen(value) {
  open.value = value

  try {
    window.localStorage.setItem(SIDEBAR_STORAGE_KEY, value ? '0' : '1')
  } catch {
    // The choice lasts for this page instead.
  }
}

function setOpenMobile(value) {
  openMobile.value = value
}

// Helper to toggle the sidebar.
function toggleSidebar() {
  return isMobile.value ? setOpenMobile(!openMobile.value) : setOpen(!open.value)
}

useEventListener('keydown', (event) => {
  if (event.key === SIDEBAR_KEYBOARD_SHORTCUT && (event.metaKey || event.ctrlKey)) {
    event.preventDefault()
    toggleSidebar()
  }
})

// We add a state so that we can do data-state="expanded" or "collapsed".
// This makes it easier to style the sidebar with Tailwind classes.
const state = computed(() => (open.value ? 'expanded' : 'collapsed'))

provideSidebarContext({
  state,
  open,
  setOpen,
  isMobile,
  openMobile,
  setOpenMobile,
  toggleSidebar,
})
</script>

<template>
  <TooltipProvider :delay-duration="0">
    <div
      data-slot="sidebar-wrapper"
      :style="{
        '--sidebar-width': SIDEBAR_WIDTH,
        '--sidebar-width-icon': SIDEBAR_WIDTH_ICON,
      }"
      :class="cn('group/sidebar-wrapper flex min-h-svh w-full', props.class)"
      v-bind="$attrs"
    >
      <slot />
    </div>
  </TooltipProvider>
</template>
