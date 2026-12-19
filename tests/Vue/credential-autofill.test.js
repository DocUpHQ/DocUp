// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

/*
 * RM-339, RM-348: Chrome filled the dashboard sign-in into a forge's access
 * token and an identity provider's client secret. It ignores
 * autocomplete="off" beside a password field; "new-password" is the value it
 * honours. Outside the pages where a person types their OWN password (signing
 * in, the account page), every password field is somebody else's credential,
 * so each one must say so, and must ask password managers to leave it alone.
 */
const pages = join(import.meta.dirname, '../../resources/js/Pages')
const own = ['Auth', 'Account']

function vueFiles(dir) {
  return readdirSync(dir, { withFileTypes: true }).flatMap((entry) =>
    entry.isDirectory()
      ? vueFiles(join(dir, entry.name))
      : entry.name.endsWith('.vue')
        ? [join(dir, entry.name)]
        : [],
  )
}

/** Every element written with `type="password"`, as its whole opening tag. */
function passwordFields(source) {
  return [...source.matchAll(/<(Input|FormField|input)\b[^>]*?type="password"[^>]*?\/?>/gs)].map(
    (match) => match[0],
  )
}

describe('credential fields that are not the person’s own password', () => {
  const files = readdirSync(pages)
    .filter((name) => !own.includes(name))
    .flatMap((name) => vueFiles(join(pages, name)))
  const fields = files.flatMap((file) =>
    passwordFields(readFileSync(file, 'utf8')).map((tag) => [file.slice(pages.length + 1), tag]),
  )

  it('are found, so this test is looking at something', () => {
    expect(fields.length).toBeGreaterThanOrEqual(4)
  })

  it.each(fields)('%s: is not filled with the sign-in password', (file, tag) => {
    expect(tag).toContain('autocomplete="new-password"')
    expect(tag).toContain('data-1p-ignore')
    expect(tag).toContain('data-lpignore="true"')
  })

  it.each([
    ['Organisations/Repositories.vue', 'name="username"'],
    ['Projects/Access.vue', 'name="client_id"'],
  ])('%s: the name beside it is not filled with the sign-in email', (file, name) => {
    const source = readFileSync(join(pages, file), 'utf8')
    const tag = source.match(new RegExp(`<(Input|FormField)\\b[^>]*?${name}[^>]*?/>`, 's'))[0]

    expect(tag).toContain('autocomplete="off"')
    expect(tag).toContain('data-1p-ignore')
  })
})
