// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/*
 * 🛑 §8.16.10's search-as-you-type, in the runtime.
 *
 * > §8.16.10: "Search MUST support project, collection and version filters,
 * > cross-project search within a collection, a public search API, and search
 * > analytics. Query strings MUST round-trip escaped, injected filter
 * > parameters MUST be ignored, and the penalty-box limiter MUST return 429
 * > under abuse."
 *
 * `chrome-keyboard.test.mjs` asserts the keyboard behaviour of §8.15.8's
 * combobox. This file asserts the three things search adds to it, and the one
 * thing it must never do:
 *
 * 1. **The debounce**, because a request per keystroke multiplies §8.16.6's
 *    per-query budget by the length of a word.
 * 2. **Dropping a stale response**, because several requests are in flight at
 *    once and they do not come back in order.
 * 3. **Highlight segments rendered as nodes**, which is the whole reason the
 *    server sends `{text, mark}` pairs rather than offsets or markup.
 * 4. 🛑 **Never rendering a document's own bytes as markup.** A title is a
 *    tenant's string, and §8.14.8 forbids raw-HTML assignment in this runtime
 *    for exactly that reason.
 */

import { strict as assert } from 'node:assert'
import test from 'node:test'
import { SEARCH_DEBOUNCE_MS, payload, run, typeSearch } from './harness.mjs'

/** The payload with search switched on, as an indexed project's would be. */
function searchable(overrides = {}) {
    return payload({
        search: { enabled: true, endpoint: '/_/search', takeover: false, selector: "input[type='search']" },
        ...overrides,
    })
}

/** A stubbed search endpoint that answers every query with the same body. */
function answering(body) {
    return (url) => url.includes('/_/search')
        ? Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) })
        : null
}

/** Open the modal and hand back the input and the status region. */
async function open(options) {
    const context = await run(options)
    const input = context.shadow.querySelector('[data-docup-search]')
    const button = Array.from(context.shadow.querySelectorAll('button'))
        .find((node) => node.textContent === 'Search')

    button.click()

    return { context, input, status: context.shadow.querySelector('.status') }
}

test('§8.15.6: a result is opened by a click, and in a new tab by the ways a link is (RM-477)', async () => {
    const { context, input } = await open({
        data: searchable(),
        respond: answering({
            query: 'install',
            results: [
                { title: 'Install', href: '/en/v1/guide.html#install' },
                { title: 'Not an address', href: 'javascript:alert(1)' },
            ],
        }),
    })
    const opened = []
    context.window.open = (...args) => opened.push(args)

    await typeSearch(context, input, 'install')
    const click = (position, type, more = {}) => option(context, position).node
        .dispatchEvent(new context.window.MouseEvent(type, { bubbles: true, cancelable: true, ...more }))

    assert.equal(click(0, 'mousedown'), false, 'the input keeps the focus')

    click(0, 'click', { ctrlKey: true })
    click(0, 'click', { metaKey: true })
    click(0, 'auxclick', { button: 1 })
    click(0, 'auxclick', { button: 2 })
    click(1, 'click', { ctrlKey: true })
    assert.deepEqual(opened, Array(3).fill(['/en/v1/guide.html#install', '_blank', 'noopener']), 'and only an address is opened')

    // The page is at /en/v1/guide.html, so this is a navigation jsdom can make.
    click(0, 'click')
    assert.equal(context.window.location.hash, '#install')
    assert.equal(context.shadow.querySelector('#docup-search').hasAttribute('hidden'), true, 'the dialog does not cover the section')

    context.close()
})

/** Every search request the runtime made, in order. */
function searches(context) {
    return context.requests.filter((request) => request.url.includes('/_/search'))
}

/** One option's rendered parts. */
function option(context, position) {
    const node = context.shadow.querySelector('#docup-result-' + position)

    return {
        node,
        title: node?.querySelector('.title'),
        note: node?.querySelector('.note'),
        excerpt: node?.querySelector('.excerpt'),
        marks: Array.from(node?.querySelectorAll('mark') ?? []).map((mark) => mark.textContent),
    }
}

test('§8.16.10: typing a word costs one request, not one per letter', async () => {
    const { context, input } = await open({ data: searchable(), respond: answering({ results: [] }) })

    for (const value of ['i', 'in', 'ins', 'inst', 'insta', 'instal', 'install']) {
        input.value = value
        input.dispatchEvent(new context.window.Event('input', { bubbles: true }))
    }

    await new Promise((resolve) => setTimeout(resolve, SEARCH_DEBOUNCE_MS + 20))

    const sent = searches(context)

    assert.equal(sent.length, 1, 'seven keystrokes, one query')
    assert.ok(sent[0].url.endsWith('q=install'), 'and it is the final term: ' + sent[0].url)

    context.close()
})

test('§8.16.10: clearing the input collapses the list without waiting', async () => {
    const { context, input } = await open({
        data: searchable(),
        respond: answering({ results: [{ title: 'Installing', href: '/a' }] }),
    })

    await typeSearch(context, input, 'install')

    assert.equal(input.getAttribute('aria-expanded'), 'true')

    /*
     * 🛑 No wait. Clearing the box is a reader asking for the list to go away,
     * and the debounce is the one place where making them wait for that would
     * be visible — so the empty case is handled on the keystroke.
     */
    input.value = ''
    input.dispatchEvent(new context.window.Event('input', { bubbles: true }))

    assert.equal(input.getAttribute('aria-expanded'), 'false', 'the listbox collapsed at once')
    assert.equal(context.shadow.querySelector('#docup-result-0'), null)

    context.close()
})

test('§8.16.10: a response that answers a superseded query is dropped', async () => {
    const pending = new Map()

    const { context, input } = await open({
        data: searchable(),
        respond: (url) => {
            if (!url.includes('/_/search')) {
                return null
            }

            const term = decodeURIComponent(url.split('q=')[1] ?? '')

            return new Promise((resolve) => {
                pending.set(term, (body) => resolve({
                    ok: true,
                    status: 200,
                    json: () => Promise.resolve(body),
                }))
            })
        },
    })

    /* Two real queries, one after the other, with neither answered yet. */
    await typeSearch(context, input, 'ins')
    await typeSearch(context, input, 'install')

    assert.equal(pending.size, 2, 'both queries went out')

    /*
     * 🛑 The slow first query answers LAST, which is the ordering a browser
     * produces whenever one connection stalls. Without the echo check the
     * reader would end up looking at the results for `ins` while `install` is
     * in the box.
     */
    pending.get('install')({ query: 'install', results: [{ title: 'Installing', href: '/b' }] })
    await new Promise((resolve) => setTimeout(resolve, 0))

    pending.get('ins')({ query: 'ins', results: [{ title: 'Inspecting', href: '/a' }] })
    await new Promise((resolve) => setTimeout(resolve, 0))

    assert.equal(option(context, 0).title.textContent, 'Installing', 'the current query won')
    assert.equal(context.shadow.querySelector('#docup-result-1'), null, 'and the stale list did not append')

    context.close()
})

test('§8.16.10: a response whose echoed query disagrees is dropped', async () => {
    /*
     * 🛑 A second, separate check from the one above. `pending` catches a
     * response the reader has moved past; this catches a response that arrived
     * for the current query and answers a different one — a proxy that mixed
     * two readers' responses, or a cache keyed on the wrong thing. It is the
     * failure that would otherwise show one reader another's results.
     */
    const { context, input } = await open({
        data: searchable(),
        respond: answering({ query: 'something else entirely', results: [{ title: 'Wrong', href: '/w' }] }),
    })

    await typeSearch(context, input, 'install')

    assert.equal(context.shadow.querySelector('#docup-result-0'), null, 'nothing was rendered')
    assert.equal(input.getAttribute('aria-expanded'), 'false')

    context.close()
})

test('§8.16.10: highlight segments render as mark elements', async () => {
    const { context, input } = await open({
        data: searchable(),
        respond: answering({
            query: 'needle',
            results: [{
                title: 'Finding the needle',
                href: '/a',
                project: 'demo',
                version: 'v1',
                excerpt: 'A paragraph with the needle in it.',
                title_highlight: [
                    { text: 'Finding the ', mark: false },
                    { text: 'needle', mark: true },
                ],
                highlight: [
                    { text: 'A paragraph with the ', mark: false },
                    { text: 'needle', mark: true },
                    { text: ' in it.', mark: false },
                ],
            }],
        }),
    })

    await typeSearch(context, input, 'needle')

    const first = option(context, 0)

    assert.deepEqual(first.marks, ['needle', 'needle'], 'both the title and the excerpt are marked')

    /*
     * 🛑 The segments reproduce the text exactly. That is the property that
     * makes the plain `excerpt` field and the marked one unable to disagree,
     * and it is the one assertion that would fail if anything were inserted,
     * dropped or escaped on the way through.
     */
    assert.equal(first.title.textContent, 'Finding the needle')
    assert.equal(first.excerpt.textContent, 'A paragraph with the needle in it.')

    /* A real <mark>, which carries its own semantics for a screen reader. */
    assert.equal(first.title.querySelector('mark').tagName.toLowerCase(), 'mark')

    context.close()
})

test('§8.16.10: a result with no highlight field still renders its excerpt', async () => {
    /*
     * §8.1.11's additive contract. `highlight` was added without a contract
     * version bump precisely because a consumer that knows nothing of it
     * renders `excerpt` and is correct — so the runtime must still do that when
     * the field is absent, which is what an older server or a cached response
     * looks like.
     */
    const { context, input } = await open({
        data: searchable(),
        respond: answering({
            results: [{ title: 'Plain', href: '/a', excerpt: 'No segments here.' }],
        }),
    })

    await typeSearch(context, input, 'plain')

    const first = option(context, 0)

    assert.equal(first.title.textContent, 'Plain')
    assert.equal(first.excerpt.textContent, 'No segments here.')
    assert.deepEqual(first.marks, [], 'nothing is marked, and nothing is invented')

    context.close()
})

test('🛑 §8.14.8: a hostile title and a hostile segment are text, not markup', async () => {
    const hostile = '<img src=x onerror="alert(1)">'

    const { context, input } = await open({
        data: searchable(),
        respond: answering({
            results: [{
                title: hostile,
                href: '/a',
                excerpt: 'plain',
                title_highlight: [{ text: hostile, mark: true }],
                highlight: [{ text: '<script>alert(2)</script>', mark: false }],
            }],
        }),
    })

    await typeSearch(context, input, 'x')

    const first = option(context, 0)

    assert.equal(first.node.querySelector('img'), null, 'no element was created from the title')
    assert.equal(first.node.querySelector('script'), null)
    assert.equal(first.title.textContent, hostile, 'it is the string, with its angle brackets')
    assert.equal(first.excerpt.textContent, '<script>alert(2)</script>')

    context.close()
})

test('§8.16.10: a federated result says which project it came from', async () => {
    const { context, input } = await open({
        data: searchable(),
        respond: answering({
            results: [
                { title: 'Local', href: '/a', project: 'demo', version: 'v1' },
                { title: 'Elsewhere', href: '/api/en/v2/', project: 'api', version: 'v2' },
            ],
        }),
    })

    await typeSearch(context, input, 'anything')

    /*
     * 🛑 The project being read is not repeated and a sibling's is. Without
     * this a cross-project search gives a reader two identically titled options
     * with no way to tell them apart; with it on every option, the common case
     * is noise.
     */
    assert.equal(option(context, 0).note.textContent, 'v1', 'the current project is not repeated')
    assert.equal(option(context, 1).note.textContent, 'api · v2', 'a sibling names itself')

    context.close()
})

test('§8.16.10: a failed query says so rather than showing an empty list', async () => {
    const { context, input, status } = await open({
        data: searchable(),
        respond: (url) => url.includes('/_/search') ? Promise.reject(new Error('offline')) : null,
    })

    await typeSearch(context, input, 'install')

    assert.equal(status.textContent, 'Search is unavailable.')
    assert.equal(context.shadow.querySelector('#docup-result-0'), null)

    context.close()
})

test('RM-413: a busy search says so, not "0 results" and not unavailable', async () => {
    const { context, input, status } = await open({
        data: searchable(),
        respond: (url) => url.includes('/_/search')
            ? Promise.resolve({ ok: false, status: 503, json: () => Promise.resolve({ query: 'install', results: [] }) })
            : null,
    })

    await typeSearch(context, input, 'install')

    assert.equal(status.textContent, 'Search is busy. Try again in a moment.')
    assert.equal(context.shadow.querySelector('#docup-result-0'), null)

    context.close()
})

for (const [status, said] of [
    [429, 'Search is busy. Try again in a moment.'],
    [401, 'Search is unavailable.'],
    [500, 'Search is unavailable.'],
]) {
    test(`🛑 RM-699: a ${status} is never "0 results"`, async () => {
        const { context, input, status: line } = await open({
            data: searchable(),
            respond: (url) => url.includes('/_/search')
                ? Promise.resolve({ ok: false, status, json: () => Promise.resolve({}) })
                : null,
        })

        await typeSearch(context, input, 'install')

        assert.equal(line.textContent, said)

        context.close()
    })
}

test('🛑 RM-699: an empty search box asks for a term, not "0 results"', async () => {
    const { context, status } = await open({ data: searchable() })

    assert.equal(status.textContent, 'Type to search.')

    context.close()
})

test('§8.16.10: a superseded query does not report search as unavailable', async () => {
    /*
     * 🛑 An abort is this code deciding the answer no longer matters, not a
     * failure. If it reached the error path, a reader who did nothing but keep
     * typing would see "Search is unavailable" flash under the box on almost
     * every word.
     */
    const resolvers = []
    const signals = []

    /*
     * The stub rejects the way fetch does when its signal fires, with a
     * DOMException named AbortError. One that never settled could not tell
     * whether the error path ignores an abort (RM-761, B69-5).
     */
    const { context, input, status } = await open({
        data: searchable(),
        respond: (url, init) => url.includes('/_/search')
            ? new Promise((resolve, reject) => {
                resolvers.push(resolve)
                signals.push(init?.signal)
                init?.signal?.addEventListener('abort', () => reject(new DOMException('The operation was aborted.', 'AbortError')))
            })
            : null,
    })

    await typeSearch(context, input, 'ins')
    await typeSearch(context, input, 'install')

    assert.equal(signals.length, 2, 'two queries were sent')
    assert.equal(signals[0]?.aborted, true, 'the first query was aborted by the second')
    assert.notEqual(status.textContent, 'Search is unavailable.', 'the abort reached the error path')

    /* The last one answers; the aborted first has already been rejected. */
    resolvers.at(-1)({
        ok: true,
        status: 200,
        json: () => Promise.resolve({ query: 'install', results: [{ title: 'Installing', href: '/b' }] }),
    })

    await new Promise((resolve) => setTimeout(resolve, 0))

    assert.equal(status.textContent, '1 result', 'the count, not an error')
    assert.equal(option(context, 0).title.textContent, 'Installing')

    context.close()
})

test('§8.16.10: the query is sent encoded, and the endpoint comes from the payload', async () => {
    const { context, input } = await open({
        data: searchable({
            search: { enabled: true, endpoint: '/_/search', takeover: false, selector: "input[type='search']" },
        }),
        respond: answering({ results: [] }),
    })

    await typeSearch(context, input, '<script>&"x"')

    const sent = searches(context)

    assert.equal(sent.length, 1)
    assert.ok(sent[0].url.startsWith('/_/search?q='), 'the endpoint is the payload\'s: ' + sent[0].url)
    assert.ok(!sent[0].url.includes('<'), 'nothing raw reaches the query string: ' + sent[0].url)
    assert.equal(sent[0].init.credentials, 'same-origin', 'the reader\'s cookie goes with it')

    context.close()
})

/*
 * 🛑 §8.17.1's consent assertion on the search request.
 *
 * `search_queries` carries the same daily visitor hash a page view does, so
 * `DOCUP_ANALYTICS_CONSENT_MODE=required` has to govern it — and the server
 * cannot see `window`, so the assertion travels on the request. These three
 * cases are the client half of that; `AnalyticsGate` and
 * `tests/Feature/Analytics/ConsentScopeTest.php` are the server half.
 *
 * The amendment that created them (2026-12-06) is recorded on
 * `App\Analytics\AnalyticsGate` and in §8.17.1.
 */

/** The analytics block of a measuring installation in `required` mode. */
function measuring(signal = 'ourConsent') {
    return { enabled: true, endpoint: '/_/analytics', consent: { mode: 'required', signal } }
}

test('§8.17.1: a consented reader\'s search carries the assertion', async () => {
    const { context, input } = await open({
        before: 'window.ourConsent = true',
        data: searchable({ analytics: measuring() }),
        respond: answering({ results: [] }),
    })

    await typeSearch(context, input, 'install')

    const sent = searches(context)

    assert.equal(sent.length, 1)
    assert.ok(sent[0].url.includes('&consent=1'), 'the assertion rides the search: ' + sent[0].url)

    context.close()
})

test('🛑 §8.17.1: without consent the search still goes out, carrying nothing', async () => {
    /*
     * 🛑 Both halves, and the first is the important one. A consent mode that
     * withheld search RESULTS would be a worse defect than the one this
     * enforcement fixes: a reader who refuses a consent dialog is still owed
     * the answer they asked for. So the request must be made, and must simply
     * not assert anything.
     */
    const { context, input } = await open({
        before: "window.ourConsent = 'pending'",
        data: searchable({ analytics: measuring() }),
        respond: answering({ results: [] }),
    })

    await typeSearch(context, input, 'install')

    const sent = searches(context)

    assert.equal(sent.length, 1, 'the search is still performed')
    assert.ok(!sent[0].url.includes('consent'), 'and asserts nothing: ' + sent[0].url)

    context.close()
})

test('§8.17.1: an installation that measures nothing sends no assertion either', async () => {
    /*
     * `analytics.enabled` already combines both of §8.17.1's switches, so an
     * installation or project that is off has nothing to assert about — and the
     * gate would refuse on the switch before it reached consent. Asserted so
     * the parameter cannot become unconditional decoration on every search
     * request on every installation.
     */
    const { context, input } = await open({
        before: 'window.ourConsent = true',
        data: searchable(),
        respond: answering({ results: [] }),
    })

    await typeSearch(context, input, 'install')

    assert.ok(!searches(context)[0].url.includes('consent'), 'analytics off, nothing asserted')

    context.close()
})
