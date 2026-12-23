// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { describe, expect, it, vi } from 'vitest'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import {
  EMAIL,
  REDACTED,
  TOKEN_PATTERNS,
  scrubEvent,
  scrubText,
  startErrorReporting,
} from '../../resources/js/error-reporting.js'

/*
 * RM-376 (SPEC 15.1): the dashboard's errors, from the browser to Sentry.
 * What starts it, what it is configured to collect, and what an event may
 * carry when it leaves.
 */

/** A stand-in for `@sentry/vue`, recording how it was started. */
function fakeSentry() {
  const integration = (name) => vi.fn((options) => ({ name, options }))

  return {
    init: vi.fn(),
    vueIntegration: integration('Vue'),
    eventFiltersIntegration: integration('EventFilters'),
    globalHandlersIntegration: integration('GlobalHandlers'),
    linkedErrorsIntegration: integration('LinkedErrors'),
    dedupeIntegration: integration('Dedupe'),
  }
}

function fakeRouter() {
  const listeners = {}

  return {
    on: (name, listener) => (listeners[name] = listener),
    navigate: (component) => listeners.navigate?.({ detail: { page: { component } } }),
  }
}

const settings = {
  dsn: 'https://publickey@o1.ingest.sentry.io/42',
  environment: 'production',
  release: '1.0.0',
}

describe('error reporting: starting', () => {
  it('loads nothing and starts nothing without a DSN', async () => {
    const load = vi.fn()

    expect(
      await startErrorReporting({}, { component: 'Home', props: {} }, fakeRouter(), load),
    ).toBe(false)
    expect(
      await startErrorReporting(
        {},
        { component: 'Home', props: { errorReporting: null } },
        fakeRouter(),
        load,
      ),
    ).toBe(false)
    expect(load).not.toHaveBeenCalled()
  })

  it('starts with errors only: no PII, props, breadcrumbs, tracing or replay', async () => {
    const Sentry = fakeSentry()
    const app = { name: 'dashboard' }

    await startErrorReporting(
      app,
      { component: 'Home', props: { errorReporting: settings } },
      fakeRouter(),
      async () => Sentry,
    )

    const options = Sentry.init.mock.calls[0][0]
    expect(options).toMatchObject({
      app,
      dsn: settings.dsn,
      environment: 'production',
      release: '1.0.0',
      sendDefaultPii: false,
      attachProps: false,
      defaultIntegrations: false,
    })
    expect(options.dataCollection).toMatchObject({
      userInfo: false,
      cookies: false,
      httpHeaders: false,
      httpBodies: [],
      urlQueryParams: false,
      stackFrameVariables: false,
    })
    expect(options.tracesSampleRate).toBeUndefined()
    expect(options.replaysSessionSampleRate).toBeUndefined()
    expect(options.integrations.map((integration) => integration.name)).toEqual([
      'Vue',
      'EventFilters',
      'GlobalHandlers',
      'LinkedErrors',
      'Dedupe',
    ])
    expect(options.integrations[0].options).toEqual({ app, attachProps: false })
    expect(options.beforeBreadcrumb({ category: 'ui.click' })).toBeNull()
  })

  // RM-702: a frame whose filename is the page's address leaves with neither
  // the code in its path nor its query.
  it('keeps only a built asset in a stack frame, never the page address', () => {
    const event = scrubEvent(
      {
        exception: {
          values: [
            {
              value: 'ResizeObserver loop completed with undelivered notifications.',
              stacktrace: {
                frames: [
                  {
                    filename:
                      'https://docs-admin.example.com/invitations/inv_secretcode123?next=/x',
                    abs_path:
                      'https://docs-admin.example.com/invitations/inv_secretcode123?next=/x',
                    vars: { token: 'inv_secretcode123' },
                    context_line: 'inv_secretcode123',
                  },
                  {
                    filename: 'https://docs-admin.example.com/build/assets/app-1a2b3c.js?v=1',
                    lineno: 3,
                  },
                ],
              },
            },
          ],
        },
      },
      'Auth/AcceptInvitation',
    )

    const [page, asset] = event.exception.values[0].stacktrace.frames
    expect(JSON.stringify(event)).not.toContain('secretcode')
    expect(JSON.stringify(event)).not.toContain('next=')
    expect(page.filename).toBe('page:Auth/AcceptInvitation')
    expect(page.vars).toBeUndefined()
    expect(asset.filename).toBe('/build/assets/app-1a2b3c.js')
    expect(asset.lineno).toBe(3)
  })

  it('names the page by the component on screen, following navigation', async () => {
    const Sentry = fakeSentry()
    const router = fakeRouter()

    await startErrorReporting(
      {},
      { component: 'Home', props: { errorReporting: settings } },
      router,
      async () => Sentry,
    )
    const { beforeSend } = Sentry.init.mock.calls[0][0]

    expect(beforeSend({}).tags.page).toBe('Home')
    router.navigate('Organisations/Members')
    expect(beforeSend({}).tags.page).toBe('Organisations/Members')
  })
})

describe('error reporting: what an event may carry', () => {
  it('sends no address, user or breadcrumbs', () => {
    const event = scrubEvent(
      {
        request: {
          url: 'https://docup.example/invitations/abc123?x=1',
          headers: { 'User-Agent': 'x' },
        },
        user: { ip_address: '203.0.113.9', email: 'a@example.com' },
        breadcrumbs: [{ category: 'navigation', data: { to: '/invitations/abc123' } }],
      },
      'Invitations/Accept',
    )

    expect(event.request).toBeUndefined()
    expect(event.user).toBeUndefined()
    expect(event.breadcrumbs).toEqual([])
    expect(event.tags).toEqual({ page: 'Invitations/Accept' })
  })

  it('redacts emails, token shapes, bearer credentials and query strings in error text', () => {
    const token = 'ghp_' + 'a'.repeat(36)
    const event = scrubEvent(
      {
        message: 'could not reach https://docup.example/s/page?share=abc123 for bob@example.org',
        exception: {
          values: [{ type: 'Error', value: `pushed with ${token}; Bearer abcdefghijklmnop` }],
        },
        extra: { nested: { note: 'owner alice@example.com' } },
      },
      'Home',
    )

    expect(event.message).toBe(
      `could not reach https://docup.example/s/page?${REDACTED} for ${EMAIL}`,
    )
    expect(event.exception.values[0].value).toBe(`pushed with ${REDACTED}; ${REDACTED}`)
    expect(event.extra.nested.note).toBe(`owner ${EMAIL}`)
  })

  /*
   * RM-786 (B70-4): one sample of each shape the server redacts, and the
   * two lists the same length, so a shape added to one is added to the other.
   */
  it('redacts every credential shape the server does', () => {
    const php = readFileSync(
      join(__dirname, '..', '..', 'app', 'Credentials', 'SecretRedactor.php'),
      'utf8',
    )
    const block = php.slice(
      php.indexOf('PATTERNS = ['),
      php.indexOf('];', php.indexOf('PATTERNS = [')),
    )
    expect(TOKEN_PATTERNS).toHaveLength(block.match(/^\s*'\//gm).length)

    const gone = `pushed with ${REDACTED}`
    const samples = [
      ['ghp_' + 'a'.repeat(36), gone],
      ['github_pat_' + 'b'.repeat(30), gone],
      ['glpat-' + 'c'.repeat(20), gone],
      ['ATBB' + 'd'.repeat(20), gone],
      ['docup_pat_' + 'e'.repeat(20), gone],
      ['-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----', gone],
      [
        'https://user:s3cret@10.0.0.5:3000/x.git',
        `pushed with https://${REDACTED}@10.0.0.5:3000/x.git`,
      ],
      ['token abcdefghijklmnop', gone],
    ]

    for (const [sample, expected] of samples) {
      expect(scrubText(`pushed with ${sample}`), sample).toBe(expected)
    }
  })

  it('leaves ordinary sentences alone', () => {
    expect(scrubText('Is the list empty? It should not be.')).toBe(
      'Is the list empty? It should not be.',
    )
  })
})
