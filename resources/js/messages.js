// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/**
 * Fill a message's `:name` placeholders, as Laravel's `__()` would have.
 *
 * Pages receive a message group whole (`'t' => __('dashboard.project')`), and
 * Laravel leaves the placeholders of a group's messages unreplaced, so the page
 * replaces them itself (§9.5.2, RM-71). A placeholder with no value is left as
 * written, so a missing parameter shows up on the page instead of vanishing.
 *
 * @param {string} message the message, from a page's `t` prop
 * @param {Record<string, string|number>} values the placeholders' values, by name
 * @returns {string}
 */
export function fill(message, values = {}) {
  return String(message).replace(/:([a-z_]+)/g, (match, name) =>
    Object.prototype.hasOwnProperty.call(values, name) ? String(values[name]) : match,
  )
}

/**
 * The `lang` for an error that may be one of DocUp's own refusals.
 *
 * A refusal is its stable identifier and then a sentence written in English
 * for whoever has to act on it: `text_refused: ...`. On a page in
 * another language a screen reader has to be told that (WCAG 3.1.2, RM-281).
 * Anything else shown in the same place comes from a message file, in the
 * page's own language.
 *
 * @param {string} text the error, as the page shows it
 * @returns {'en'|undefined}
 */
export function refusalLang(text) {
  return /^[a-z0-9._]+: /.test(String(text ?? '')) ? 'en' : undefined
}
