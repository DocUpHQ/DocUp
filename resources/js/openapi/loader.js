// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/**
 * §8.23.4's reference loader, served at `/_/openapi/loader.js` by
 * App\Http\Controllers\Serving\OpenApiLoaderController.
 *
 * Every API reference page DocUp writes names this script and nothing else of
 * its own (App\Artifacts\OpenApi\ReferencePages). It:
 *
 * 1. reads the page's reference and document from its `<main>`;
 * 2. fetches `GET /_/addons?path=<this page>` — the same request-scoped,
 *    same-origin payload the chrome reads (§8.15.2), so it is authorised
 *    exactly as the page was;
 * 3. takes the reference's renderer from it, server-side state that no
 *    repository can set (§8.23.4), and loads that renderer from this origin;
 * 4. translates §8.23.8's renderer-independent address in the URL fragment,
 *    `#op/<operationId>`, into the renderer's own deep link.
 *
 * 🛑 Nothing here fetches from another origin. The renderer's files are
 * DocUp's own, content-addressed under `/_/openapi/` (§8.23.5), and a
 * renderer the payload does not list is never loaded: the page keeps its
 * download link instead.
 *
 * 🛑 The address functions below are the browser's copy of
 * App\Artifacts\OpenApi\OperationIndex. Both are held to the vectors in
 * `tests/Fixtures/openapi/addresses.json`; change one and not the other and
 * every search result lands in the wrong place.
 */

export const PAYLOAD_PATH = '/_/addons'

export const METHODS = [
  'get',
  'put',
  'post',
  'delete',
  'options',
  'head',
  'patch',
  'trace',
  'query',
]

/** §8.23.8's slug: lower case, every run of anything but `a-z0-9` one hyphen. */
export function slug(path) {
  const value = String(path)
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')

  return value === '' ? 'root' : value
}

/**
 * An address as a URL fragment: percent-encoded as PHP's `rawurlencode()`
 * does — `encodeURIComponent` leaves `!'()*` alone, so those are encoded by
 * hand — with `/` kept.
 */
export function fragment(address) {
  return encodeURIComponent(address)
    .replace(/[!'()*]/g, (character) => '%' + character.charCodeAt(0).toString(16).toUpperCase())
    .replace(/%2F/g, '/')
}

/** The address a URL fragment names, or null when it is not one. */
export function addressFromHash(hash) {
  const raw = String(hash).replace(/^#/, '')

  if (raw === '') {
    return null
  }

  try {
    return decodeURIComponent(raw)
  } catch {
    return null
  }
}

/** A tag's address. */
export function tagAddress(name) {
  return 'tag/' + name
}

function local(document, node) {
  if (
    node === null ||
    typeof node !== 'object' ||
    typeof node.$ref !== 'string' ||
    !node.$ref.startsWith('#')
  ) {
    return node
  }

  let target = document

  for (const token of decodeURIComponent(node.$ref.slice(1)).split('/').slice(1)) {
    const key = token.replace(/~1/g, '/').replace(/~0/g, '~')

    if (
      target === null ||
      typeof target !== 'object' ||
      !Object.prototype.hasOwnProperty.call(target, key)
    ) {
      return null
    }

    target = target[key]
  }

  return target
}

/**
 * Every operation, in document order, with its address and what a renderer
 * needs to find it: method, path, `operationId` and first tag.
 */
export function operations(document) {
  const list = []
  const seen = new Set()
  const next = new Map()
  const paths =
    document && typeof document.paths === 'object' && document.paths !== null ? document.paths : {}

  for (const [path, rawItem] of Object.entries(paths)) {
    const item = local(document, rawItem)

    if (item === null || typeof item !== 'object' || Array.isArray(item)) {
      continue
    }

    for (const [method, operation] of Object.entries(item)) {
      if (
        !METHODS.includes(method) ||
        operation === null ||
        typeof operation !== 'object' ||
        Array.isArray(operation)
      ) {
        continue
      }

      const operationId =
        typeof operation.operationId === 'string' && operation.operationId !== ''
          ? operation.operationId
          : null
      const base = 'op/' + (operationId ?? method + '-' + slug(path))
      let address = base

      // RM-543: from the base's last suffix, as OperationIndex does.
      let suffix = next.get(base) ?? 2

      while (seen.has(address)) {
        address = base + '-' + suffix
        suffix += 1
      }

      next.set(base, suffix)

      seen.add(address)

      const tags = Array.isArray(operation.tags)
        ? operation.tags.filter((tag) => typeof tag === 'string' && tag !== '')
        : []

      list.push({ address, method, path, operationId, tag: tags[0] ?? null, tags })
    }
  }

  return list
}

/** The document's tags: those it declares, then any an operation names. */
export function tags(document, list = operations(document)) {
  const names = []

  for (const tag of Array.isArray(document?.tags) ? document.tags : []) {
    if (tag && typeof tag.name === 'string' && tag.name !== '' && !names.includes(tag.name)) {
      names.push(tag.name)
    }
  }

  for (const operation of list) {
    for (const tag of operation.tags) {
      if (!names.includes(tag)) {
        names.push(tag)
      }
    }
  }

  return names.map((name) => ({ name, address: tagAddress(name) }))
}

/**
 * The renderers this loader knows how to drive, by the name the payload
 * uses. Each adapter takes the mount element, the document URL, the loaded
 * renderer's files and the reference's settings, and returns an object with
 * `navigate(target)`, where target is `{kind: 'operation'|'tag', ...}`.
 *
 * Filled in by the renderer tickets; a renderer with no adapter here is
 * treated as not installed.
 */
export const adapters = {}

/**
 * The project's branding tokens (§8.14) for one colour scheme, read from the
 * payload's theme: `color.brand.primary` and the rest, by path.
 */
export function token(payload, path, scheme = 'light') {
  // 🛑 RM-707: the payload keys a token by its whole dotted name, as
  // DeliveredTheme::tokenPayload() writes it. Walking it as nested objects
  // found nothing, so ReDoc never took a project's colours or fonts.
  const node = payload?.branding?.theme?.tokens?.[path]

  const value = node?.[scheme]

  // §8.14.2's grammar already refuses url(), var() and the rest; a value is
  // still only taken when it is plainly a colour or a font list.
  return typeof value === 'string' && /^[#a-zA-Z0-9 ,.()%'"-]+$/.test(value) ? value : null
}

/** ReDoc 3's own CSS custom properties, from the project's tokens. */
export function redocVariables(payload) {
  const map = {
    '--color-primary-base': 'color.brand.primary',
    '--link-color-primary': 'color.text.link',
    '--text-color-primary': 'color.text.primary',
    '--text-color-secondary': 'color.text.secondary',
    '--bg-color': 'color.surface.page',
    '--bg-color-raised': 'color.surface.raised',
    '--border-color-primary': 'color.border.subtle',
    '--font-family-base': 'font.body',
    '--heading-font-family': 'font.heading',
    '--font-family-monospaced': 'font.mono',
    '--code-font-family': 'font.mono',
  }
  const variables = {}

  for (const [property, path] of Object.entries(map)) {
    const value = token(payload, path)

    if (value !== null) {
      variables[property] = value
    }
  }

  return variables
}

/**
 * ReDoc (Redoc CE 3, MIT): its standalone ES module's `init(spec, options,
 * element)`, given the document already fetched from this origin.
 *
 * - `disableTelemetry`: ReDoc otherwise reports usage to Redocly (§8.23.5).
 * - `sanitize`: the document's Markdown is the author's, and untrusted
 *   (§8.23.6). ReDoc strips script and event handlers from it when this is on.
 * - `downloadUrls`: the download button names the page's own `openapi.json`,
 *   authorised as the page is (§8.23.11).
 */
adapters.redoc = async ({ element, documentUrl, spec, files, payload }) => {
  loadStyle(files.style)

  for (const [property, value] of Object.entries(redocVariables(payload))) {
    element.style.setProperty(property, value)
  }

  const module = await import(files.script)

  module.init(
    spec,
    {
      disableTelemetry: true,
      sanitize: true,
      router: 'hash',
      hideDownloadButtons: false,
      downloadUrls: [{ title: 'openapi.json', url: documentUrl }],
    },
    element,
  )

  return {
    /*
     * ReDoc 3's hash router names an operation `#/<tag>/<operation id>`,
     * both lower-cased with every run of anything else made a hyphen, and a
     * tag `#/<tag>` (measured on 3.3.0). The link is looked up among the ones
     * ReDoc rendered rather than built blind, so a change in its slugs fails
     * to a no-op, never to a wrong place, and it waits while ReDoc renders.
     */
    navigate(target) {
      const slug = (value) =>
        String(value)
          .toLowerCase()
          .replace(/[^a-z0-9]+/g, '-')
          .replace(/^-+|-+$/g, '')
      const leaf =
        target.kind === 'tag' ? null : slug(target.operationId ?? target.method + '-' + target.path)
      const wanted =
        target.kind === 'tag'
          ? '#/' + slug(target.name)
          : '#/' + slug(target.tag ?? '') + '/' + leaf

      let tries = 0
      const follow = () => {
        const hrefs = [...element.querySelectorAll('a[href^="#/"]')].map((link) =>
          link.getAttribute('href'),
        )
        const hash = hrefs.includes(wanted)
          ? wanted
          : leaf === null
            ? null
            : hrefs.find((href) => href.endsWith('/' + leaf))

        if (hash) {
          location.hash = hash
        } else if (tries++ < 50) {
          setTimeout(follow, 100)
        }
      }

      follow()
    },
  }
}

/** Load a stylesheet from this origin, once. */
export function loadStyle(href) {
  // Compared as attributes rather than through a selector, because an href
  // needs no escaping to be compared.
  if (
    !href ||
    [...document.querySelectorAll('link[data-docup-openapi-style]')].some(
      (link) => link.dataset.docupOpenapiStyle === href,
    )
  ) {
    return
  }

  const link = document.createElement('link')
  link.rel = 'stylesheet'
  link.href = href
  link.dataset.docupOpenapiStyle = href
  document.head.appendChild(link)
}

/** Load a classic script from this origin and wait for it. */
export function loadScript(src) {
  return new Promise((resolve, reject) => {
    const script = document.createElement('script')
    script.src = src
    script.onload = () => resolve()
    script.onerror = () => reject(new Error('Could not load ' + src))
    document.head.appendChild(script)
  })
}

/*
 * §9.5.3: the notices are in the documentation's language, from the chrome
 * payload's strings, which lang/<locale>/reader.php writes. They were fixed in
 * English (RM-786, B40-12). English stands in only when the payload itself
 * could not be read.
 */
const NOTICES = {
  api_viewer_unavailable:
    'The API reference viewer is not available. The document above describes every operation.',
  api_document_unavailable: 'The API document could not be loaded.',
  api_try_it_out:
    "Try it out sends requests from your browser to :origins. Whether they succeed is up to that API's own CORS settings. Anything you type stays in this page.",
}

export function say(payload, key, values = {}) {
  const given = payload?.strings?.[key]
  const template = typeof given === 'string' ? given : (NOTICES[key] ?? '')

  return template.replace(/:([a-z_]+)/g, (match, name) =>
    Object.prototype.hasOwnProperty.call(values, name) ? String(values[name]) : match,
  )
}

async function fetchPayload() {
  const response = await fetch(PAYLOAD_PATH + '?path=' + encodeURIComponent(location.pathname), {
    headers: { Accept: 'application/json' },
    credentials: 'same-origin',
  })

  return response.ok ? response.json() : null
}

/** Every method "Try it out" may send, when a project administrator allows it (§8.23.7). */
export const SUBMIT_METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace']

/**
 * 🛑 Swagger UI (Apache-2.0), configured so that nothing reaches it from
 * anywhere but DocUp (§8.23.6):
 *
 * - the document is the one the loader fetched from this origin, passed as
 *   `spec`, so Swagger UI fetches nothing itself;
 * - `queryConfigEnabled: false` and no `configUrl`, so `?url=` and
 *   `?configUrl=` in the page's address change nothing (GHSA-qrmm-w75w-3wpx);
 * - `validatorUrl: 'none'`, so the document is never sent to
 *   validator.swagger.io;
 * - `persistAuthorization: false` and `withCredentials: false`, so a
 *   credential a reader types stays in this page's memory;
 * - "Try it out" (`supportedSubmitMethods`) only when the reference has an
 *   allowlist, and then a request to any other origin is refused here as
 *   well as by the page's `connect-src`.
 */
adapters.swagger_ui = async ({ element, spec, files, settings }) => {
  loadStyle(files.style)
  await loadScript(files.script)

  const allowed = new Set(settings.try_it_out_origins ?? [])
  const SwaggerUIBundle = window.SwaggerUIBundle

  SwaggerUIBundle({
    domNode: element,
    spec,
    queryConfigEnabled: false,
    validatorUrl: 'none',
    deepLinking: true,
    tryItOutEnabled: false,
    supportedSubmitMethods: allowed.size > 0 ? SUBMIT_METHODS : [],
    persistAuthorization: false,
    withCredentials: false,
    presets: [SwaggerUIBundle.presets.apis],
    layout: 'BaseLayout',
    requestInterceptor: (request) => {
      if (!allowed.has(new URL(request.url, location.href).origin)) {
        throw new Error('This origin is not allowed for Try it out.')
      }

      return request
    },
  })

  return {
    /*
     * Found by what Swagger UI renders rather than by its deep-link ids:
     * an operation is the block whose method and `data-path` match, so one
     * without an `operationId` is found as surely as one with.
     */
    navigate(target) {
      let tries = 0
      const follow = () => {
        const found =
          target.kind === 'tag'
            ? [...element.querySelectorAll('.opblock-tag[data-tag]')].find(
                (tag) => tag.getAttribute('data-tag') === target.name,
              )
            : [...element.querySelectorAll('.opblock')].find(
                (block) =>
                  block
                    .querySelector('.opblock-summary-method')
                    ?.textContent.trim()
                    .toLowerCase() === target.method &&
                  block.querySelector('.opblock-summary-path')?.getAttribute('data-path') ===
                    target.path,
              )

        if (!found) {
          if (tries++ < 50) {
            setTimeout(follow, 100)
          }

          return
        }

        if (target.kind === 'operation' && !found.classList.contains('is-open')) {
          // Swagger UI 5 toggles an operation from its summary's own button.
          ;(
            found.querySelector('.opblock-summary-control') ??
            found.querySelector('.opblock-summary')
          )?.click()
        }

        found.scrollIntoView()
      }

      follow()
    },
  }
}

function notice(main, text) {
  const paragraph = document.createElement('p')
  paragraph.className = 'docup-openapi-notice'
  paragraph.textContent = text
  main.appendChild(paragraph)
}

/** Resolve an address against the document and hand it to the renderer. */
function navigateTo(instance, index, hash) {
  const address = addressFromHash(hash)

  if (address === null || typeof instance?.navigate !== 'function') {
    return
  }

  const operation = index.operations.find((candidate) => candidate.address === address)

  if (operation) {
    instance.navigate({ kind: 'operation', ...operation })

    return
  }

  const tag = index.tags.find((candidate) => candidate.address === address)

  if (tag) {
    instance.navigate({ kind: 'tag', ...tag })
  }
}

export async function boot() {
  const main = document.getElementById('docup-openapi')

  if (!main) {
    return
  }

  const reference = main.dataset.reference
  const documentUrl = new URL(main.dataset.document ?? 'openapi.json', location.href).href

  // Same origin only: a page is DocUp's own, but nothing here follows a
  // document URL to anywhere else, whatever the attribute says.
  if (new URL(documentUrl).origin !== location.origin) {
    return
  }

  const payload = await fetchPayload().catch(() => null)
  const settings = payload?.openapi?.references?.[reference]
  const renderer = settings?.renderer
  const files = renderer ? payload?.openapi?.renderers?.[renderer] : null
  const adapter = renderer ? adapters[renderer] : null

  if (!settings || !files || !adapter) {
    notice(main, say(payload, 'api_viewer_unavailable'))

    return
  }

  const response = await fetch(documentUrl, {
    credentials: 'same-origin',
    headers: { Accept: 'application/json' },
  })
  const spec = response.ok ? await response.json() : null

  if (spec === null) {
    notice(main, say(payload, 'api_document_unavailable'))

    return
  }

  const index = { operations: operations(spec) }
  index.tags = tags(spec, index.operations)

  const mount = document.createElement('div')
  mount.className = 'docup-openapi-mount'
  main.appendChild(mount)

  // A renderer with a hash router reads `#op/…` as a route of its own and
  // starts somewhere else (measured on ReDoc 3.3.0). So an address is taken
  // out of the URL before the renderer starts, and followed once it has.
  const arrivedAt = location.hash
  const isAddress = (() => {
    const address = addressFromHash(arrivedAt)

    return (
      address !== null &&
      (index.operations.some((operation) => operation.address === address) ||
        index.tags.some((tag) => tag.address === address))
    )
  })()

  if (isAddress) {
    history.replaceState(history.state, '', location.pathname + location.search)
  }

  // §8.23.7: "The page states that the API's own CORS policy decides
  // whether a call succeeds."
  if (renderer === 'swagger_ui' && (settings.try_it_out_origins ?? []).length > 0) {
    notice(
      main,
      say(payload, 'api_try_it_out', { origins: settings.try_it_out_origins.join(', ') }),
    )
  }

  const instance = await adapter({
    element: mount,
    documentUrl,
    spec,
    files,
    settings,
    index,
    payload,
  })

  navigateTo(instance, index, isAddress ? arrivedAt : location.hash)
  window.addEventListener('hashchange', () => navigateTo(instance, index, location.hash))
}

if (typeof window !== 'undefined' && typeof document !== 'undefined') {
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => boot())
  } else {
    boot()
  }
}
