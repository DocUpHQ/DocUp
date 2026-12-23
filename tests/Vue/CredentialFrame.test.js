// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import { mount } from './mount.js'

const errors = reactive({})
vi.mock('@inertiajs/vue3', () => ({
  Head: { render: () => null },
  useForm: (fields) =>
    reactive({ ...fields, errors, processing: false, post: vi.fn(), reset: vi.fn() }),
}))

const { default: Login } = await import('../../resources/js/Pages/Auth/Login.vue')
const { default: ForgotPassword } = await import('../../resources/js/Pages/Auth/ForgotPassword.vue')

const t = new Proxy(
  {},
  {
    get: (_, key) =>
      typeof key === 'string' && !key.startsWith('__v') && key !== 'then' && key !== 'toJSON'
        ? `[${key}]`
        : undefined,
    has: () => true,
  },
)

/*
 * RM-323 (§17 P48): the pages somebody reaches before they are signed in
 * share one frame from the component kit, so the way in looks like the
 * dashboard behind it.
 *
 * 🛑 SPEC 8.14.12: a credential-entry page carries installation branding
 * only. These tests hold the frame to what it does with that branding, and
 * to carrying none where none was given.
 */
describe('CredentialFrame', () => {
  let view

  afterEach(() => {
    view?.unmount()
    for (const key of Object.keys(errors)) delete errors[key]
  })

  const branding = (overrides = {}) => ({
    installation: 'DocUp',
    logo: null,
    favicon: null,
    stylesheet: null,
    tokens: {},
    ...overrides,
  })

  it('puts the page in one main landmark, under one heading', async () => {
    view = await mount(Login, { branding: branding(), t })

    expect(view.el.querySelectorAll('main')).toHaveLength(1)
    expect(view.el.querySelectorAll('h1')).toHaveLength(1)
    expect(view.el.querySelector('main h1').textContent.trim()).toBe('DocUp')
  })

  it("wears DocUp's own mark until the installation is branded", async () => {
    view = await mount(Login, { branding: branding(), t })

    expect(view.el.querySelector('[data-docup-mark]')).not.toBeNull()
    expect(view.el.querySelector('[data-installation-logo]')).toBeNull()
  })

  it("shows the installation's logo and name in place of DocUp's", async () => {
    view = await mount(Login, {
      branding: branding({ installation: 'Acme Docs', logo: '/_/installation/logo' }),
      t,
    })

    const logo = view.el.querySelector('[data-installation-logo]')
    expect(logo.getAttribute('src')).toBe('/_/installation/logo')
    expect(logo.getAttribute('alt')).toBe('Acme Docs')
    expect(view.el.querySelector('[data-docup-mark]')).toBeNull()
    expect(view.el.querySelector('h1').textContent.trim()).toBe('Acme Docs')
  })

  // An installation renamed but with no logo is not DocUp, and gets no DocUp mark.
  it('shows no mark at all for an installation with a name and no logo', async () => {
    view = await mount(Login, { branding: branding({ installation: 'Acme Docs' }), t })

    expect(view.el.querySelector('[data-docup-mark]')).toBeNull()
    expect(view.el.querySelector('[data-installation-logo]')).toBeNull()
  })

  /*
   * RM-74 found the tokens written as `[object Object]`. The frame sends them
   * through `themeVariables`, so a light and dark pair arrives as a colour.
   */
  it("declares the installation's colours on the page, as colours", async () => {
    view = await mount(Login, {
      branding: branding({
        tokens: { 'color.brand.primary': { light: '#7a1fa2', dark: '#d9a8f0' } },
      }),
      t,
    })

    const frame = view.el.querySelector('[data-installation-branding]')
    const declared = frame.style.getPropertyValue('--docup-color-brand-primary')
    expect(declared).toBe('light-dark(#7a1fa2, #d9a8f0)')
    expect(frame.getAttribute('style')).not.toContain('[object')
  })

  /*
   * RM-784 (B39-16): the text on the installation's page surface takes the
   * installation's text colours, so a navy light-mode page does not carry
   * the kit's near-black heading. In dark mode the surface and the text are
   * both the kit's.
   */
  it("writes the text on the installation's surface in the installation's text colours", async () => {
    view = await mount(Login, { branding: branding(), t })

    const frame = view.el.querySelector('[data-installation-branding]').className
    expect(frame).toContain('bg-[var(--docup-color-surface-page,var(--background))]')
    expect(frame).toContain('text-[var(--docup-color-text-primary,var(--foreground))]')
    expect(frame).toContain('dark:text-foreground')
    expect(frame).not.toMatch(/(^|\s)text-foreground(\s|$)/)
  })

  // The button's colour is the installation's where it has one, the kit's where not.
  it("gives the sign-in button the installation's brand colour, with the kit's behind it", async () => {
    view = await mount(Login, { branding: branding(), t })

    const classes = view.el.querySelector('button[type="submit"]').className
    expect(classes).toContain('bg-[var(--docup-color-brand-primary,var(--primary))]')
    expect(classes).toContain(
      'text-[var(--docup-color-brand-on-primary,var(--primary-foreground))]',
    )
  })

  it('carries no installation branding on a page that was given none', async () => {
    view = await mount(ForgotPassword, { installationName: 'DocUp', t })

    expect(view.el.querySelector('[data-installation-branding]')).toBeNull()
    expect(view.el.querySelector('[data-installation-logo]')).toBeNull()
    expect(view.el.querySelector('main h1').textContent.trim()).toBe('[title]')
  })

  // §9.5.1 (WCAG 3.3.1, 4.1.3): the refusal is tied to its field and announced.
  it('ties what the server said to the field it said it about', async () => {
    errors.email = 'These credentials do not match our records.'
    view = await mount(Login, { branding: branding(), t })

    const field = view.el.querySelector('#email')
    const message = view.el.querySelector('#email-error')
    expect(message.getAttribute('role')).toBe('alert')
    expect(field.getAttribute('aria-invalid')).toBe('true')
    expect(field.getAttribute('aria-describedby')).toBe('email-error')
    expect(view.el.querySelector('#password').hasAttribute('aria-invalid')).toBe(false)
  })

  // Good news waits its turn; only a refusal interrupts (WCAG 4.1.3).
  it('announces a status politely', async () => {
    view = await mount(Login, { branding: branding(), status: 'Password changed.', t })

    const status = view.el.querySelector('[role="status"]')
    expect(status.textContent.trim()).toBe('Password changed.')
    expect(view.el.querySelector('[role="alert"]')).toBeNull()
  })
})
