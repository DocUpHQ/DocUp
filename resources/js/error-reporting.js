// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/**
 * The dashboard's own errors, sent to Sentry when the operator set a browser
 * DSN (SPEC 15.1, RM-376).
 *
 * 🛑 Off unless the server shares `errorReporting` with the page, which it
 * does only when DOCUP_SENTRY_BROWSER_DSN is set. With none, `@sentry/vue`
 * is never downloaded: it is imported dynamically, so Vite builds it into a
 * chunk of its own that only this function asks for.
 *
 * 🛑 Only the dashboard. Documentation pages are not built from this
 * bundle, and `ErrorReportingArchitectureTest` holds that no other script
 * imports `@sentry`.
 *
 * What an event may carry is decided in {@link scrubEvent}, and it is less
 * than the SDK would send by default:
 *
 * - no URL, query string, referrer or user agent: the page is named by its
 *   Inertia component (`Organisations/Members`), because some dashboard paths
 *   carry a code (`/invitations/{code}`) and some queries carry a token;
 * - no user, no breadcrumbs (they record clicks, console lines and request
 *   URLs), no component props (a page's props include people's names and
 *   email addresses), and Sentry told not to infer an IP address;
 * - error text with email addresses, token shapes, bearer credentials and
 *   query strings replaced, using the same shapes as the server's
 *   `SecretRedactor` (§8.5.21);
 * - no tracing, no session replay, no user feedback widget.
 */

/** The replacement for an email address, as the server writes it. */
export const EMAIL = '[email]'

/** The replacement for anything else removed. */
export const REDACTED = '[redacted]'

/**
 * Credential shapes, mirroring `App\Credentials\SecretRedactor::PATTERNS`, in
 * its order. A shape added there belongs here too: error-reporting.test.js
 * counts both lists and scrubs one sample of each shape (RM-786, B70-4).
 */
export const TOKEN_PATTERNS = [
  /\bgh[pousr]_[A-Za-z0-9]{16,255}\b/g,
  /\bgithub_pat_[A-Za-z0-9_]{20,255}\b/g,
  /\bgl(?:pat|rt|dt|ft|soat|agent)-[A-Za-z0-9_-]{16,255}\b/g,
  /\bAT(?:BB|CTT)[A-Za-z0-9_\-=]{8,255}\b/g,
  /\bdocup(?:_[a-z]+)?_[A-Za-z0-9_-]{16,255}\b/g,
  /-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z ]*PRIVATE KEY-----/g,
  // A credential in a URL authority, which an IP or a bare host name leaves
  // the email pattern blind to. The scheme and host stay.
  /(?<=:\/\/)[^/\s:@]+:[^/\s@]+(?=@)/g,
  /\b(?:Bearer|Basic|token)\s+[A-Za-z0-9_\-.=+/]{12,}/gi,
]

const EMAIL_PATTERN = /[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/g

/** A query string, which is where share tokens travel. */
const QUERY_PATTERN = /\?[^\s"'<>]+/g

/** One string with credentials, email addresses and query strings replaced. */
export function scrubText(text) {
  if (typeof text !== 'string') return text

  // The credential shapes first, as the server applies them: the email pattern
  // would otherwise take `password@host` and leave the user name beside it.
  let scrubbed = text

  for (const pattern of TOKEN_PATTERNS) {
    scrubbed = scrubbed.replace(pattern, REDACTED)
  }

  return scrubbed.replace(EMAIL_PATTERN, EMAIL).replace(QUERY_PATTERN, `?${REDACTED}`)
}

/** Any value, its strings scrubbed at every depth. */
function scrubValue(value, depth = 0) {
  if (typeof value === 'string') return scrubText(value)
  if (value === null || typeof value !== 'object') return value
  if (depth >= 8) return REDACTED
  if (Array.isArray(value)) return value.map((item) => scrubValue(item, depth + 1))

  return Object.fromEntries(
    Object.entries(value).map(([key, inner]) => [key, scrubValue(inner, depth + 1)]),
  )
}

/**
 * The SDK's `beforeSend`: the event as it may leave, named by `page`.
 *
 * @param {object} event the SDK's event
 * @param {string|null} page the Inertia component on screen
 * @returns {object}
 */
/*
 * A built asset, the only file a frame may name: Vite's output under
 * /build/assets/, kept as its path alone.
 */
const ASSET_PATTERN = /^(?:[a-z][a-z0-9+.-]*:\/\/[^/]+)?(\/build\/assets\/[^?#\s]+)/i

/**
 * 🛑 RM-702: a stack frame may name only a built asset. An error with no
 * stack of its own, such as Chrome's ResizeObserver loop error, gets a frame
 * whose filename is the page's full address, so an invitation or password
 * reset code in the path or query went to Sentry. Any other filename becomes
 * the page's component, and what a frame carries beside it is dropped.
 */
function scrubFrame(frame, page) {
  for (const key of ['filename', 'abs_path']) {
    if (typeof frame[key] !== 'string') continue
    const asset = ASSET_PATTERN.exec(frame[key])
    frame[key] = asset ? asset[1] : `page:${page ?? 'unknown'}`
  }

  delete frame.vars
  delete frame.pre_context
  delete frame.context_line
  delete frame.post_context
  if (typeof frame.module === 'string' && !ASSET_PATTERN.test(frame.module)) delete frame.module

  return frame
}

export function scrubEvent(event, page) {
  delete event.request
  delete event.user
  event.breadcrumbs = []

  if (event.message) event.message = scrubText(event.message)

  for (const exception of event.exception?.values ?? []) {
    exception.value = scrubText(exception.value)
    for (const frame of exception.stacktrace?.frames ?? []) scrubFrame(frame, page)
  }

  for (const thread of event.threads?.values ?? []) {
    for (const frame of thread.stacktrace?.frames ?? []) scrubFrame(frame, page)
  }

  if (event.extra) event.extra = scrubValue(event.extra)
  if (event.contexts) event.contexts = scrubValue(event.contexts)

  event.tags = { ...scrubValue(event.tags ?? {}), page: page ?? 'unknown' }

  return event
}

/**
 * Start reporting, if the server asked for it.
 *
 * @param {import('vue').App} app the dashboard's Vue app
 * @param {{component: string, props: {errorReporting?: {dsn: string, environment: string, release: string|null}}}} initialPage Inertia's first page
 * @param {{on: Function}} router Inertia's router, to follow the page being shown
 * @param {() => Promise<Record<string, Function>>} load how `@sentry/vue` is fetched; a test passes its own
 * @returns {Promise<boolean>} whether reporting started
 */
export async function startErrorReporting(
  app,
  initialPage,
  router,
  load = () => import('@sentry/vue'),
) {
  const settings = initialPage?.props?.errorReporting

  if (!settings?.dsn) return false

  let page = initialPage.component ?? null
  router.on('navigate', (navigation) => {
    page = navigation.detail?.page?.component ?? page
  })

  const Sentry = await load()

  Sentry.init({
    app,
    dsn: settings.dsn,
    environment: settings.environment,
    release: settings.release ?? undefined,
    sendDefaultPii: false,
    attachProps: false,

    // 🛑 In this SDK `dataCollection` decides, not `sendDefaultPii`, and its
    // `userInfo` defaults to on: each event then says `infer_ip: "auto"`, and
    // Sentry's server records the sender's IP address from the connection.
    // Found by sending a real event to a listener. Everything off.
    dataCollection: {
      userInfo: false,
      cookies: false,
      httpHeaders: false,
      httpBodies: [],
      urlQueryParams: false,
      graphQL: { document: false, variables: false },
      genAI: { inputs: false, outputs: false },
      mcp: { inputs: false, outputs: false },
      databaseQueryData: false,
      queues: false,
      stackFrameVariables: false,
    },

    // Only what reports an error. The defaults add breadcrumbs, request data
    // (URL, user agent, referrer) and browser-session tracking.
    defaultIntegrations: false,
    integrations: [
      Sentry.vueIntegration({ app, attachProps: false }),
      // The SDK's own filter of known browser noise, which the defaults carried.
      Sentry.eventFiltersIntegration(),
      Sentry.globalHandlersIntegration(),
      Sentry.linkedErrorsIntegration(),
      Sentry.dedupeIntegration(),
    ],

    beforeSend: (event) => scrubEvent(event, page),
    beforeBreadcrumb: () => null,
  })

  return true
}
