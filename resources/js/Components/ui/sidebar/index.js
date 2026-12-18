// SPDX-FileCopyrightText: 2023 unovue
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: MIT AND Apache-2.0

import { cva } from 'class-variance-authority'

export { default as Sidebar } from './Sidebar.vue'
export { default as SidebarContent } from './SidebarContent.vue'
export { default as SidebarGroup } from './SidebarGroup.vue'
export { default as SidebarGroupLabel } from './SidebarGroupLabel.vue'
export { default as SidebarHeader } from './SidebarHeader.vue'
export { default as SidebarInset } from './SidebarInset.vue'
export { default as SidebarMenu } from './SidebarMenu.vue'
export { default as SidebarMenuButton } from './SidebarMenuButton.vue'
export { default as SidebarMenuItem } from './SidebarMenuItem.vue'
export { default as SidebarProvider } from './SidebarProvider.vue'

export { useSidebar } from './utils'

/*
 * DocUp's changes to the kit's menu button:
 *
 * - 🛑 No truncation. A label too long for the sidebar wraps, and the row
 *   grows: text cut off with an ellipsis cannot be got back at 320px or with
 *   wider text spacing (WCAG 1.4.10, 1.4.12).
 * - Rows are 44px, the height of every other control.
 * - The current page takes the brand tint and a blue icon, so it reads as
 *   chosen and not merely hovered.
 */
export const sidebarMenuButtonVariants = cva(
  'peer/menu-button flex w-full items-center gap-3 rounded-md px-3 py-2 text-left text-sm font-medium text-muted-foreground outline-hidden ring-sidebar-ring hover:bg-sidebar-accent hover:text-sidebar-accent-foreground focus-visible:ring-2 active:bg-sidebar-accent active:text-sidebar-accent-foreground disabled:pointer-events-none disabled:opacity-50 aria-disabled:pointer-events-none aria-disabled:opacity-50 data-[active=true]:bg-primary-subtle data-[active=true]:font-semibold data-[active=true]:text-sidebar-foreground data-[active=true]:[&>svg]:text-sidebar-primary data-[state=open]:hover:bg-sidebar-accent data-[state=open]:hover:text-sidebar-accent-foreground group-data-[collapsible=icon]:size-11! group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:p-0! [&>span:last-child]:min-w-0 [&>span:last-child]:break-words group-data-[collapsible=icon]:[&>span:last-child]:sr-only [&>svg]:size-5 [&>svg]:shrink-0',
  {
    variants: {
      variant: {
        default: 'hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
      },
      size: {
        default: 'min-h-11 text-sm',
      },
    },
    defaultVariants: { variant: 'default', size: 'default' },
  },
)
