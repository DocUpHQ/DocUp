// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { describe, expect, it } from 'vitest'
import { themeVariables } from '../../resources/js/branding.js'

/*
 * The credential page's installation tokens arrive as `{ light, dark }`
 * pairs (CredentialPageBranding::serialise). RM-74 found them written as
 * `[object Object]`, which left the sign-in button without a colour.
 */
describe('themeVariables', () => {
  const tokens = {
    'color.brand.primary': { light: '#0b5cd5', dark: '#4d93ff' },
    'color.brand.on-primary': { light: '#ffffff', dark: '#06111f' },
    'color.text.link': { light: '#0b5cd5', dark: '#0b5cd5' },
    'font.body': { light: 'system-ui, sans-serif', dark: 'system-ui, sans-serif' },
    'radius.small': { light: '4px', dark: '4px' },
  }

  it('gives a colour that differs by scheme both values, resolved by the scheme', () => {
    expect(themeVariables(tokens)['--docup-color-brand-primary']).toBe(
      'light-dark(#0b5cd5, #4d93ff)',
    )
    expect(themeVariables(tokens)['--docup-color-brand-on-primary']).toBe(
      'light-dark(#ffffff, #06111f)',
    )
  })

  it('gives a colour the schemes share, and every non-colour token, its plain value', () => {
    expect(themeVariables(tokens)['--docup-color-text-link']).toBe('#0b5cd5')
    expect(themeVariables(tokens)['--docup-font-body']).toBe('system-ui, sans-serif')
    expect(themeVariables(tokens)['--docup-radius-small']).toBe('4px')
  })

  it('never writes an object as a value', () => {
    for (const value of Object.values(themeVariables(tokens))) {
      expect(value).not.toContain('[object')
    }
  })

  it('lets light-dark() follow the reader, as the dark: classes do', () => {
    expect(themeVariables(tokens)['color-scheme']).toBe('light dark')
    expect(themeVariables(undefined)).toEqual({ 'color-scheme': 'light dark' })
  })

  it('keeps a token that arrives as a plain string', () => {
    expect(themeVariables({ 'color.focus.ring': '#0b5cd5' })['--docup-color-focus-ring']).toBe(
      '#0b5cd5',
    )
  })
})
