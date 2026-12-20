// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/**
 * §8.23.5: "Renderers are vendored at pinned versions, built into DocUp's
 * release and served content-addressed under `/_/openapi/` (§20.2)."
 *
 * Run by `npm run build`, after Vite, so it lands in `public/build` with the
 * rest of the release's assets (Vite empties that directory first). Each
 * renderer's file is copied from the exact version `package.json` pins and
 * named by the first 20 hex characters of its SHA-256, so a new release's
 * renderer has a new URL and may be cached for ever. The manifest it writes,
 * `public/build/openapi/renderers.json`, is the only list
 * App\Artifacts\OpenApiRenderers serves from.
 *
 * 🛑 Nothing is fetched. The bytes come from `node_modules`, installed by
 * `npm ci` from the committed lock, so the release carries exactly the
 * version the lock names and its SBOM lists.
 */

import { log } from 'node:console'
import { createHash } from 'node:crypto'
import { copyFileSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { argv } from 'node:process'
import { fileURLToPath } from 'node:url'

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..')
const output = join(root, 'public', 'build', 'openapi')

/** Each renderer: its package, and the files the loader needs from it. */
export const RENDERERS = {
  redoc: { package: 'redoc', script: 'bundles/redoc.standalone.js', style: null },
  swagger_ui: {
    package: 'swagger-ui-dist',
    script: 'swagger-ui-bundle.js',
    style: 'swagger-ui.css',
  },
}

function contentName(path, extension) {
  return createHash('sha256').update(readFileSync(path)).digest('hex').slice(0, 20) + extension
}

export function build() {
  const manifest = {}

  for (const [name, renderer] of Object.entries(RENDERERS)) {
    const packageDirectory = join(root, 'node_modules', renderer.package)
    const version = JSON.parse(readFileSync(join(packageDirectory, 'package.json'), 'utf8')).version
    const directory = join(output, name)

    mkdirSync(directory, { recursive: true })

    const entry = { version, script: null, style: null }

    for (const kind of ['script', 'style']) {
      if (renderer[kind] === null) {
        continue
      }

      const source = join(packageDirectory, renderer[kind])
      const file = contentName(source, kind === 'script' ? '.js' : '.css')

      copyFileSync(source, join(directory, file))
      entry[kind] = file
    }

    manifest[name] = entry
  }

  writeFileSync(join(output, 'renderers.json'), JSON.stringify(manifest, null, 2) + '\n')

  return manifest
}

if (argv[1] === fileURLToPath(import.meta.url)) {
  const manifest = build()

  for (const [name, entry] of Object.entries(manifest)) {
    log(
      `openapi renderer ${name} ${entry.version}: ${entry.script}${entry.style ? ' ' + entry.style : ''}`,
    )
  }
}
