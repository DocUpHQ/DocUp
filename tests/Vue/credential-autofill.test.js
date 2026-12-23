// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { parse } from 'vue/compiler-sfc'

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

/*
 * Every password field in a template, found by parsing it rather than by a
 * pattern: an arrow handler's `>` in an earlier attribute, or a bound
 * `:type`, hid a field from the pattern, and the floor of four let half of
 * them drop out unnoticed (RM-773, B70-7). Each is returned with its
 * attributes, static and bound, by name.
 */
function passwordFields(source) {
  const { descriptor } = parse(source)
  const found = []
  const walk = (node) => {
    if (node.type === 1) {
      const attributes = Object.fromEntries(
        node.props.map((prop) =>
          prop.type === 6
            ? [prop.name, prop.value?.content ?? '']
            : [`:${prop.arg?.content ?? prop.name}`, prop.exp?.content ?? ''],
        ),
      )
      const password = attributes.type === 'password' || /password/.test(attributes[':type'] ?? '')

      if (password) {
        found.push({ tag: node.loc.source.split('\n')[0], attributes })
      }
    }

    node.children?.forEach(walk)
  }

  descriptor.template?.ast.children.forEach(walk)

  return found
}

describe('credential fields that are not the person’s own password', () => {
  const files = readdirSync(pages)
    .filter((name) => !own.includes(name))
    .flatMap((name) => vueFiles(join(pages, name)))
  const fields = files.flatMap((file) =>
    passwordFields(readFileSync(file, 'utf8')).map((field) => [
      file.slice(pages.length + 1),
      field,
    ]),
  )

  it('are found, every one of them, so this test is looking at everything', () => {
    // Every `type="password"` written in these files is a field the parser found.
    const written = files.reduce(
      (count, file) => count + (readFileSync(file, 'utf8').match(/type="password"/g) ?? []).length,
      0,
    )

    expect(fields.length).toBeGreaterThanOrEqual(8)
    expect(fields.filter(([, field]) => field.attributes.type === 'password')).toHaveLength(written)
  })

  it.each(fields)('%s: is not filled with the sign-in password', (file, field) => {
    expect(field.attributes.autocomplete, field.tag).toBe('new-password')
    expect(field.attributes, field.tag).toHaveProperty('data-1p-ignore')
    expect(field.attributes['data-lpignore'], field.tag).toBe('true')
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
