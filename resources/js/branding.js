// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/**
 * The installation theme's tokens as inline custom properties for a
 * credential page (§8.14.12), named after the registry key
 * (`color.brand.primary` → `--docup-color-brand-primary`).
 *
 * 🛑 Each token arrives as a `{ light, dark }` pair, because
 * `CredentialPageBranding` serialises both schemes. Stringifying the pair
 * wrote `[object Object]` into every property. An inline value outranks the
 * installation stylesheet, so the sign-in button lost its colour in both
 * schemes, and the browser test comparing it with the token saw two
 * transparent colours and passed (RM-74).
 *
 * A colour whose schemes differ becomes `light-dark(light, dark)`, which
 * resolves against the element's `color-scheme`. That is set to
 * `light dark` here, so the tokens follow the reader's system preference,
 * as the page's Tailwind `dark:` classes do. Following the installation's
 * `scheme.default` instead would put light tokens on a dark page whenever
 * the two disagreed. Other tokens (fonts, radii) take the light value, since
 * `light-dark()` accepts colours only.
 *
 * Vue sets these through the CSSOM, which the dashboard's CSP permits; a
 * style attribute in markup would need 'unsafe-inline'.
 *
 * @param {Record<string, {light: string, dark: string}|string>|undefined} tokens the page's `branding.tokens`
 * @returns {Record<string, string>} property → value, for a `:style` binding
 */
export function themeVariables(tokens) {
  /*
   * `light dark` follows the system. A person who chose a scheme in the
   * dashboard (`theme.js`) has it on the root element, and the page's `dark:`
   * classes follow that choice, so the tokens must too: light tokens under
   * dark classes is the mismatch the paragraph above describes.
   */
  const chosen =
    typeof document === 'undefined' ? undefined : document.documentElement.dataset.theme
  const variables = {
    'color-scheme': chosen === 'light' || chosen === 'dark' ? chosen : 'light dark',
  }

  for (const [name, value] of Object.entries(tokens ?? {})) {
    const property = `--docup-${name.replaceAll('.', '-')}`

    if (value === null || typeof value !== 'object') {
      variables[property] = String(value)
      continue
    }

    const light = String(value.light ?? '')
    const dark = String(value.dark ?? light)

    variables[property] =
      name.startsWith('color.') && light !== dark ? `light-dark(${light}, ${dark})` : light
  }

  return variables
}
