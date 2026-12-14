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
