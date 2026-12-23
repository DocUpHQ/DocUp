// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/**
 * §8.23.8: the reader's browser computes the same operation addresses as
 * App\Artifacts\OpenApi\OperationIndex, from the same document. Both are held
 * to `tests/Fixtures/openapi/addresses.json` (OperationIndexTest is the PHP
 * half), so a search hit or a nav link lands on its operation whichever side
 * computed the address.
 */

import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import {
  addressFromHash,
  fragment,
  operations,
  say,
  slug,
  tags,
} from '../../resources/js/openapi/loader.js'

const vectors = JSON.parse(
  readFileSync(new URL('../Fixtures/openapi/addresses.json', import.meta.url), 'utf8'),
)

test('every operation address matches the shared vectors', () => {
  assert.deepEqual(
    operations(vectors.document).map((operation) => operation.address),
    vectors.operations,
  )
})

test('every tag address matches the shared vectors', () => {
  assert.deepEqual(
    tags(vectors.document).map((tag) => tag.address),
    vectors.tags,
  )
})

test('every fragment matches the shared vectors, and reads back as its address', () => {
  for (const [address, expected] of Object.entries(vectors.fragments)) {
    assert.equal(fragment(address), expected)
    assert.equal(addressFromHash('#' + expected), address)
  }
})

test('a fragment that is not valid percent-encoding is no address', () => {
  assert.equal(addressFromHash('#op/%E0%A4%A'), null)
  assert.equal(addressFromHash(''), null)
})

test('the slug matches the PHP slug for the empty and the root path', () => {
  assert.equal(slug('/'), 'root')
  assert.equal(slug('/Pets/{petId}'), 'pets-petid')
})

test("ReDoc takes the project's branding tokens as its own CSS variables", async () => {
  const { redocVariables } = await import('../../resources/js/openapi/loader.js')
  const payload = {
    branding: {
      theme: {
        // The shape DeliveredTheme::tokenPayload() delivers: one key per dotted name (RM-707).
        tokens: {
          'color.brand.primary': { light: '#a21f6b', dark: null },
          'color.text.link': { light: '#0b5cd5', dark: null },
          'font.body': { light: 'Inter, system-ui, sans-serif', dark: null },
        },
      },
    },
  }

  const variables = redocVariables(payload)
  assert.equal(variables['--color-primary-base'], '#a21f6b')
  assert.equal(variables['--link-color-primary'], '#0b5cd5')
  assert.equal(variables['--font-family-base'], 'Inter, system-ui, sans-serif')
  assert.equal(
    variables['--bg-color'],
    undefined,
    'a token the project does not set is left to ReDoc',
  )
})

test('a token value that is not plainly a colour or a font list is not taken', async () => {
  const { redocVariables } = await import('../../resources/js/openapi/loader.js')
  const payload = {
    branding: {
      theme: {
        tokens: {
          'color.brand.primary': { light: 'red; background: url(https://evil.example/x)', dark: null },
        },
      },
    },
  }

  assert.deepEqual(redocVariables(payload), {})
})

// RM-786 (B40-12): the reference page's notices are in the documentation's language.
test('the notices take the payload\'s strings, and fill the origins', () => {
  const french = { strings: { api_try_it_out: 'Envoie vers :origins.' } }

  assert.equal(say(french, 'api_try_it_out', { origins: 'https://api.example' }), 'Envoie vers https://api.example.')
  assert.match(say(null, 'api_document_unavailable'), /could not be loaded/)
})
