// SPDX-FileCopyrightText: 2023 unovue
// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: MIT AND Apache-2.0

import { createContext } from 'reka-ui'

// The key the first shell used (RM-318), so a choice already made is kept.
export const SIDEBAR_STORAGE_KEY = 'docup.sidebar.collapsed'
export const SIDEBAR_WIDTH = '16.5rem'
export const SIDEBAR_WIDTH_MOBILE = '18rem'
export const SIDEBAR_WIDTH_ICON = '4.25rem'
export const SIDEBAR_KEYBOARD_SHORTCUT = 'b'
export const SIDEBAR_MOBILE_BREAKPOINT = 768

export const [useSidebar, provideSidebarContext] = createContext('Sidebar')
