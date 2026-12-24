// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/*
 * The requirements that are runtime behaviour and nothing else: the
 * cross-reference rewriter (§8.7.17), the search takeover (§8.15.12),
 * `chrome_mode` (§8.15.7), and the analytics beacon with §8.17.1's consent
 * hook and §8.17.7's feedback widget.
 *
 * Each is a claim about what the runtime does to **somebody else's page**, so
 * each is tested against one — a document with a generator's own markup in it,
 * not a fixture shaped for the assertion.
 *
 * 🛑 The consent tests are the reason this file is the whole of §8.17.1's
 * enforcement evidence. Consent is browser state the server cannot observe, so
 * the client IS the enforcement point — `App\Analytics\AnalyticsGate` records
 * what that costs, including that a forged request bypasses it — and a
 * regression here would not fail a single PHP test.
 */

import { strict as assert } from 'node:assert'
import test from 'node:test'
import { beaconText, feedbackPanel, hostOf, payload, run } from './harness.mjs'

/**
 * A page as MkDocs Material writes one, with a cross-reference in it.
 *
 * The search markup is Material's real shape, and the `role="search"` on the
 * wrapper is the load-bearing part: Material's input is `type="text"`, so
 * §8.15.12's documented default selector —
 * `input[type='search'], [role='search'] input` — reaches it through the
 * SECOND half of that pair and not the first. A fixture without the role
 * passed the takeover test for the wrong reason, which is how this was found.
 */
const MKDOCS = '<div class="md-search__inner" role="search">'
    + '<form class="md-search__form" name="search">'
    + '<input type="text" class="md-search__input" name="query" placeholder="Search" aria-label="Search">'
    + '</form></div>'
    + '<main>'
    + '<a id="xref" href="/_/x/handbook/guide/auth.html">the handbook</a>'
    + '<a id="xref-root" href="/_/x/handbook/">the handbook root</a>'
    + '<a id="unknown" href="/_/x/no-such/page.html">a typo</a>'
    + '<a id="ordinary" href="/en/v1/other.html">an ordinary link</a>'
    + '<img id="asset" src="/_/x/handbook/logo.png" alt="logo">'
    + '</main>'

const MAP = { handbook: '/en/v1/handbook/' }

test('§8.7.17: the rewriter resolves a known component and leaves the rest alone', async () => {
    const context = await run({ body: MKDOCS, data: payload({ cross_references: MAP }) })
    const { document } = context

    assert.equal(
        document.getElementById('xref').getAttribute('href'),
        '/en/v1/handbook/guide/auth.html',
        'a known component is rewritten to base + path',
    )

    assert.equal(
        document.getElementById('xref-root').getAttribute('href'),
        '/en/v1/handbook/',
        'a reference to the component root resolves to the base',
    )

    /*
     * 🛑 An unknown component is LEFT ALONE, so the server still answers it with
     * §8.7.16's 404. §8.7.16: "sending every typo to the home page is how a
     * broken link becomes invisible" — and a client-side guess would make that
     * invisible twice over, because nobody sees a 404 that never happens.
     */
    assert.equal(document.getElementById('unknown').getAttribute('href'), '/_/x/no-such/page.html')

    assert.equal(document.getElementById('ordinary').getAttribute('href'), '/en/v1/other.html')

    /*
     * 🛑 `href` only. §8.7.17 asks for "visible hrefs for humans"; rewriting a
     * `src` would change what the page FETCHES, and the 302 already answers it
     * correctly for a no-JavaScript reader.
     */
    assert.equal(document.getElementById('asset').getAttribute('src'), '/_/x/handbook/logo.png')

    // The rewritten links are marked, so the change is attributable in a DOM
    // somebody is debugging.
    assert.equal(document.getElementById('xref').getAttribute('data-docup-xref'), 'handbook')

    context.close()
})

test('§8.7.17: an empty map rewrites nothing', async () => {
    const context = await run({ body: MKDOCS })

    assert.equal(context.document.getElementById('xref').getAttribute('href'), '/_/x/handbook/guide/auth.html')

    context.close()
})

test('§8.17.1: the beacon is silent while analytics is off', async () => {
    const context = await run({ body: MKDOCS })

    assert.deepEqual(context.beacons, [], 'nothing is sent with analytics off')

    context.close()
})

/**
 * §8.17.1's payload for an installation and a project that are BOTH on, with
 * the operator asserting a lawful basis established elsewhere.
 *
 * `assumed` is used by most of these tests because the alternative is setting a
 * global in every one of them; the `required` default gets its own two tests
 * below, which are the ones that matter.
 */
const MEASURING = { enabled: true, endpoint: '/_/analytics', consent: { mode: 'assumed', signal: null } }

test('§8.17.3: the beacon carries the event and the path and nothing identifying', async () => {
    const context = await run({ body: MKDOCS, data: payload({ analytics: MEASURING }) })

    assert.equal(context.beacons.length, 1, 'one beacon per page view')
    assert.equal(context.beacons[0].url, '/_/analytics')

    const body = JSON.parse(await beaconText(context, 0))

    /*
     * 🛑 Two keys, and the SHAPE is the control. §8.17's compliance posture
     * is why the payload is this thin, and it is thin here rather than filtered
     * at the server so that there is nothing to filter: no referrer, no screen
     * dimensions, no client hints, no identifier of any kind.
     *
     * 🛑 `build` is absent, and its absence is §8.9.4's requirement rather
     * than a tidy-up. §8.9.4 permits a project to be resolved from the request's
     * host and path and from nothing else, so a build id in a reader-supplied
     * body could only ever be ignored or be a trusted project-resolution input
     * arriving from a reader — and the second is the thing §8.9.4 exists to
     * forbid. This assertion fails if it comes back.
     */
    assert.deepEqual(Object.keys(body).sort(), ['event', 'path'])
    assert.equal(body.event, 'view')
    assert.equal(body.path, '/en/v1/guide.html')

    context.close()
})

test('🛑 §8.17.1: in the default consent mode an unsignalled page records nothing', async () => {
    /*
     * 🛑 The failure direction that cannot create a liability for the
     * operator. A documentation site with no consent platform at all sends
     * nothing — not "sends until told to stop" — and this is the test that
     * fails if the default is ever flipped for convenience.
     */
    const context = await run({
        body: MKDOCS,
        data: payload({
            analytics: { enabled: true, endpoint: '/_/analytics', consent: { mode: 'required', signal: 'docupAnalyticsConsent' } },
        }),
    })

    assert.deepEqual(context.beacons, [], 'no signal, no measurement')

    context.close()
})

test('§8.17.1: the consent signal is read by name, as a strict true', async () => {
    const context = await run({
        body: MKDOCS,
        /*
         * Set BEFORE the runtime, as a consent platform would: the global is
         * the operator's own, named in their configuration, and the runtime
         * looks it up on `window` rather than evaluating the name.
         */
        before: "window.ourConsent = true",
        data: payload({
            analytics: { enabled: true, endpoint: '/_/analytics', consent: { mode: 'required', signal: 'ourConsent' } },
        }),
    })

    assert.equal(context.beacons.length, 1, 'consented, so recorded')

    context.close()
})

test('🛑 §8.17.1: a truthy consent signal that is not true records nothing', async () => {
    /*
     * 🛑 The case a truthiness check gets wrong. A consent platform that
     * writes the string `pending` into its global has not consented, and `no`
     * is truthy too — so the runtime compares against `true` and this is the
     * test that holds it there.
     */
    const context = await run({
        body: MKDOCS,
        before: "window.ourConsent = 'pending'",
        data: payload({
            analytics: { enabled: true, endpoint: '/_/analytics', consent: { mode: 'required', signal: 'ourConsent' } },
        }),
    })

    assert.deepEqual(context.beacons, [], 'pending is not consent')

    context.close()
})

test('§8.17.7: the feedback widget is absent while analytics is off', async () => {
    /*
     * A question whose answer has nowhere to go is not asked. See
     * `renderFeedback` for why that is the honest behaviour rather than a
     * missing feature.
     */
    const context = await run({ body: MKDOCS })

    assert.equal(feedbackPanel(context), null, 'nothing to ask on an installation that is not measuring')

    context.close()
})

test('§8.17.7: the feedback widget asks, and a click reports the answer', async () => {
    const context = await run({ body: MKDOCS, data: payload({ analytics: MEASURING }) })
    const panel = feedbackPanel(context)

    assert.ok(panel, 'the widget renders where measurement is on')
    assert.equal(panel.querySelector('.question').textContent, 'Was this page helpful?')

    /*
     * 🛑 At the END of the body, and in a root of its own. §4.3/6 forbids
     * moving the generator's nodes to make room for chrome, so the widget sits
     * after the document rather than inside it — and the generator's `<main>`
     * is still the body's second child, untouched.
     */
    const hosts = [...context.document.body.children].filter((node) => node.tagName.toLowerCase().startsWith('docup-chrome'))

    assert.equal(hosts.length, 2, 'the bar and the widget are separate hosts')
    assert.equal(context.document.body.lastElementChild, hosts[1], 'the widget is last')
    assert.ok(context.shadows.length >= 2, 'each host has its own closed root')

    const [yes, no] = panel.querySelectorAll('button')

    assert.equal(yes.textContent, 'Yes')
    assert.equal(no.textContent, 'No')

    no.dispatchEvent(new context.window.Event('click'))

    assert.equal(context.beacons.length, 2, 'the page view, then the answer')

    const body = JSON.parse(await beaconText(context, 1))

    /*
     * 🛑 Three keys: the event, the path and the opinion. No free text —
     * `page_feedback` has no column for one, deliberately, because a comment
     * box on a documentation page is an unbounded personal-data intake that
     * §8.17.5's redaction could not meaningfully clean.
     */
    assert.deepEqual(Object.keys(body).sort(), ['event', 'helpful', 'path'])
    assert.equal(body.event, 'feedback')
    assert.equal(body.helpful, false)

    /*
     * Disabled after answering, and the outcome is announced rather than
     * merely shown — a reader who clicks and hears nothing cannot tell whether
     * the click registered.
     */
    assert.equal(yes.disabled, true)
    assert.equal(no.disabled, true)
    assert.equal(panel.querySelector('.outcome').getAttribute('role'), 'status')
    assert.equal(panel.querySelector('.outcome').textContent, 'Thank you.')

    context.close()
})

test('🛑 §8.17.7: an answer that cannot be recorded is not thanked for', async () => {
    /*
     * 🛑 The widget renders without consent because consent can arrive
     * after load — but an answer dropped at click time says so. A thank-you
     * for an answer that went nowhere is a small lie told on every page, and it
     * is the one a reader has no way to detect.
     */
    const context = await run({
        body: MKDOCS,
        data: payload({
            analytics: { enabled: true, endpoint: '/_/analytics', consent: { mode: 'required', signal: 'ourConsent' } },
        }),
    })

    const panel = feedbackPanel(context)

    assert.ok(panel, 'the question is still asked')

    panel.querySelectorAll('button')[0].dispatchEvent(new context.window.Event('click'))

    assert.deepEqual(context.beacons, [], 'and nothing is sent')
    assert.match(panel.querySelector('.outcome').textContent, /^Not recorded/)

    /*
     * 🛑 And the buttons are STILL live. The first version disabled both on
     * any click, which made the behaviour this widget's docblock promises
     * impossible: consent is browser state that can change after load, so a
     * reader who is told consent is missing, accepts the operator's dialog and
     * turns back to answer must find a button that still works.
     */
    for (const button of panel.querySelectorAll('button')) {
        assert.equal(button.disabled, false, 'a refused answer must not spend the reader’s only chance to give it')
    }

    context.close()
})

test('🛑 §8.17.1: consent granted after a refused click is honoured', async () => {
    /*
     * The whole point of resolving consent at click time rather than at load,
     * asserted end to end: refused, then granted, then recorded. Without this
     * the previous test passes against an implementation that disables the
     * buttons on refusal, because nothing ever tries the second click.
     */
    const context = await run({
        body: MKDOCS,
        data: payload({
            analytics: { enabled: true, endpoint: '/_/analytics', consent: { mode: 'required', signal: 'ourConsent' } },
        }),
    })

    const panel = feedbackPanel(context)
    const [yes] = panel.querySelectorAll('button')

    yes.dispatchEvent(new context.window.Event('click'))
    assert.deepEqual(context.beacons, [], 'nothing before consent')

    /*
     * 🛑 The enabled state is asserted DIRECTLY, and that is the assertion
     * that does the work here. `dispatchEvent` in jsdom fires a click listener
     * even on a disabled button - verified, not assumed - so a test that only
     * clicked twice and checked for a beacon would pass against the very
     * implementation this exists to rule out, the one that disabled both
     * buttons on the refused click. The reader's browser would not have sent
     * that second click at all.
     */
    assert.equal(yes.disabled, false, 'the button a real reader would have to press is still pressable')

    /* The operator's consent platform resolves, as it does on a real page. */
    context.window.ourConsent = true

    yes.dispatchEvent(new context.window.Event('click'))

    assert.equal(context.beacons.length, 1, 'the second click is recorded')

    const body = JSON.parse(await beaconText(context, 0))

    assert.equal(body.event, 'feedback')
    assert.equal(body.helpful, true)
    assert.equal(panel.querySelector('.outcome').textContent, 'Thank you.')
    assert.equal(yes.disabled, true, 'and now the answer is away, the buttons rest')

    context.close()
})

/** What the server sends for a project that is indexed and lets DocUp take its box over. */
const TAKEN = {
    search: { enabled: true, endpoint: '/_/search', takeover: true, selector: "input[type='search'], [role='search'] input" },
}

/** Press a key in the generator's own box, and say whether the page still acted on it. */
function press(context, control, key, more = {}) {
    return control.dispatchEvent(new context.window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...more }))
}

test('§8.15.8: closing the search leaves the reader on the box it was opened from (RM-476)', async () => {
    const context = await run({ body: MKDOCS, data: payload(TAKEN) })
    const control = context.document.querySelector('.md-search__input')
    const modal = context.shadow.querySelector('#docup-search')
    const input = context.shadow.querySelector('[data-docup-search]')

    control.focus()
    assert.equal(modal.hasAttribute('hidden'), true, 'the focus alone opens nothing (3.2.1)')

    control.click()
    assert.equal(modal.hasAttribute('hidden'), false)

    input.dispatchEvent(new context.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }))

    assert.equal(modal.hasAttribute('hidden'), true, 'and it stays closed')
    assert.equal(context.document.activeElement, control, 'the focus is back')
    assert.equal(press(context, control, 'Tab'), true, 'and Tab leaves it (2.1.2)')
    assert.equal(modal.hasAttribute('hidden'), true)

    context.close()
})

test('§8.15.12: typing in the generator box begins the search in DocUp', async () => {
    const context = await run({ body: MKDOCS, data: payload(TAKEN) })
    const control = context.document.querySelector('.md-search__input')
    const modal = context.shadow.querySelector('#docup-search')

    for (const [key, more] of [['ArrowDown'], ['Shift'], ['Process'], ['c', { ctrlKey: true }], ['c', { metaKey: true }], ['a', { isComposing: true }]]) {
        assert.equal(press(context, control, key, more), true, `${key} is left to the page`)
        assert.equal(modal.hasAttribute('hidden'), true)
    }

    assert.equal(press(context, control, 'i'), false)
    assert.equal(modal.hasAttribute('hidden'), false)
    assert.equal(context.shadow.querySelector('[data-docup-search]').value, 'i', 'the first letter is not lost')

    context.close()
})

test('§8.15.12: the takeover intercepts the generator control without removing it', async () => {
    const context = await run({ body: MKDOCS, data: payload(TAKEN) })
    const control = context.document.querySelector('.md-search__input')

    assert.ok(control, 'the generator control is still in the document')
    assert.equal(control.getAttribute('data-docup-takeover'), '', 'and is marked as taken over')

    /*
     * 🛑 Intercepted, not removed or disabled. If chrome's modal fails to open —
     * an old browser, a thrown error — the reader is left with a working
     * generator search rather than a dead box. Removing it would break search
     * for exactly the readers the feature is for.
     */
    assert.equal(control.hasAttribute('disabled'), false)
    assert.equal(control.isConnected, true)

    control.click()

    const modal = context.shadow.querySelector('#docup-search')

    assert.ok(modal, 'chrome has a search modal')
    assert.equal(modal.hasAttribute('hidden'), false, 'clicking the generator control opens it')

    context.close()
})

test('§8.15.12: takeover disabled leaves the generator control untouched', async () => {
    const context = await run({
        body: MKDOCS,
        data: payload({
            search: { enabled: false, endpoint: null, takeover: false, selector: "input[type='search']" },
        }),
    })

    const control = context.document.querySelector('.md-search__input')

    assert.equal(control.hasAttribute('data-docup-takeover'), false, '§8.15.12: "untouched"')

    context.close()
})

test('§8.15.12: an invalid selector does not stop chrome rendering', async () => {
    /*
     * The selector is per-project configuration and arrives as a string. An
     * invalid one is a configuration mistake, not a reason to lose the version
     * switcher — and it leaves the generator's own search working, which is
     * §8.15.12's MUST.
     */
    const context = await run({
        body: MKDOCS,
        data: payload({
            search: { enabled: false, endpoint: null, takeover: true, selector: 'input[type=' },
        }),
    })

    assert.ok(context.shadow?.querySelector('[data-docup-switcher]'), 'chrome still rendered')
    assert.equal(
        context.document.querySelector('.md-search__input').hasAttribute('data-docup-takeover'),
        false,
    )

    context.close()
})

test('§8.15.7: chrome_mode off touches nothing at all', async () => {
    const context = await run({
        body: MKDOCS,
        data: payload({ chrome_mode: 'off', cross_references: MAP, analytics: MEASURING }),
    })

    assert.equal(hostOf(context), null, 'no chrome element')
    assert.equal(context.shadow, null, 'no shadow root')

    /*
     * 🛑 "Nothing" means nothing: §8.15.12 requires the generator's own search
     * to be untouched in this mode, §17's criterion is that the opt-out
     * "removes chrome", and a rewriter or a beacon still running would be a
     * project that opted out and is still being acted upon.
     */
    assert.equal(context.document.getElementById('xref').getAttribute('href'), '/_/x/handbook/guide/auth.html')
    assert.equal(context.document.querySelector('.md-search__input').hasAttribute('data-docup-takeover'), false)
    assert.deepEqual(context.beacons, [])

    context.close()
})

test('§8.15.7: chrome_mode api_only renders nothing but still rewrites and reports', async () => {
    const context = await run({
        body: MKDOCS,
        data: payload({
            chrome_mode: 'api_only',
            cross_references: MAP,
            analytics: MEASURING,
        }),
    })

    assert.equal(hostOf(context), null, 'the project ships its own chrome, so DocUp renders none')

    /*
     * 🛑 But the rewriter and the beacon DO run. The cross-reference map and the
     * analytics opt-in are request-scoped facts about the document (§8.15.2)
     * rather than chrome — a project shipping its own header has the same
     * broken cross-references as one using DocUp's, and no way of its own to
     * resolve them.
     */
    assert.equal(context.document.getElementById('xref').getAttribute('href'), '/en/v1/handbook/guide/auth.html')
    assert.equal(context.beacons.length, 1)

    context.close()
})

test('an unreachable payload leaves the documentation untouched', async () => {
    /*
     * §8.15.4's posture applied to a network failure: "a reader of a
     * non-injectable artifact gets no injected chrome". The same is true of a
     * reader whose payload request failed, and the page they came for must
     * survive it intact.
     */
    const context = await run({ body: MKDOCS, data: null })

    assert.equal(hostOf(context), null)
    assert.equal(context.document.getElementById('xref').getAttribute('href'), '/_/x/handbook/guide/auth.html')
    assert.equal(context.document.querySelector('main').children.length, 5, 'the document is intact')

    context.close()
})

test('the payload is requested for the document being read, with credentials', async () => {
    const context = await run({ body: MKDOCS })

    assert.equal(context.requests.length, 1, 'one payload request per page')

    const { url, init } = context.requests[0]

    /*
     * 🛑 Origin-relative and `same-origin`, both load-bearing. §8.15.2 requires
     * the payload to be "authorised identically to the HTML", which means the
     * reader's `__Host-` grant cookie has to travel — and a configured absolute
     * host would be cross-origin on a custom domain and carry no cookie at all.
     */
    assert.ok(url.startsWith('/_/addons?path='), url)
    assert.equal(url, '/_/addons?path=' + encodeURIComponent('/en/v1/guide.html'))
    assert.equal(init.credentials, 'same-origin')

    context.close()
})

// ------------------------------------------------- §9.5.3, the chrome's words

/*
 * RM-20 (D1-06): the chrome speaks the documentation's language. The
 * payload carries the strings (`App\Addons\ChromeStrings`), and the runtime's
 * own table is only the English default for a payload that predates them.
 */
const FRENCH = {
    search: 'Rechercher',
    search_label: 'Rechercher dans cette documentation',
    feedback_question: 'Cette page vous a-t-elle été utile ?',
    feedback_yes: 'Oui',
    feedback_no: 'Non',
    feedback_thanks: 'Merci.',
    banner_old_version: 'Vous lisez la version :version, qui n’est pas la version actuelle.',
    action_old_version: 'Aller à la version actuelle',
}

test('§9.5.3: the chrome speaks the language of the strings it is given', async () => {
    const context = await run({ body: MKDOCS, lang: 'fr', data: payload({ analytics: MEASURING, strings: FRENCH }) })
    const panel = feedbackPanel(context)

    assert.equal(panel.querySelector('.question').textContent, 'Cette page vous a-t-elle été utile ?')

    const [yes, no] = panel.querySelectorAll('button')

    assert.equal(yes.textContent, 'Oui')
    assert.equal(no.textContent, 'Non')

    yes.dispatchEvent(new context.window.Event('click'))
    assert.equal(panel.querySelector('.outcome').textContent, 'Merci.')

    context.close()
})

test('§9.5.3: a banner fills its placeholders and inserts them as text', async () => {
    const banner = {
        kind: 'addons.old_version',
        tone: 'warning',
        values: { version: '<img src=x onerror=alert(1)>' },
        href: '/en/latest/',
    }
    const context = await run({ data: payload({ strings: FRENCH, notifications: [banner] }) })
    const root = context.shadows[0]
    const node = root.querySelector('.banner[data-kind="addons.old_version"]')

    assert.ok(node, 'the banner renders')
    assert.equal(
        node.querySelector('span').textContent,
        'Vous lisez la version <img src=x onerror=alert(1)>, qui n’est pas la version actuelle.',
    )
    assert.equal(node.querySelector('img'), null, '🛑 a substitution is text, never markup')
    assert.equal(node.querySelector('a').textContent, 'Aller à la version actuelle')

    context.close()
})

// RM-786 (B40-12): the version list's note was fixed in English.
test('§9.5.3: the version list says a page is absent in the documentation\'s language', async () => {
    const context = await run({ data: payload({ strings: { ...FRENCH, version_page_absent: 'page absente de cette version' } }) })
    const options = Array.from(context.shadow.querySelectorAll('#docup-versions [role="option"]'))

    assert.match(options[2].textContent, /page absente de cette version/)
    assert.ok(options.every((option) => !option.textContent.includes('page not in this version')), 'no English note')

    context.close()
})

test('§9.5.3: without strings in the payload the chrome is English, as before', async () => {
    const context = await run({ body: MKDOCS, data: payload({ analytics: MEASURING }) })

    assert.equal(feedbackPanel(context).querySelector('.question').textContent, 'Was this page helpful?')

    context.close()
})

test('the runtime defaults and lang/en/reader.php name the same strings', async () => {
    const { readFile } = await import('node:fs/promises')
    const runtime = await readFile(new URL('../../resources/js/chrome/docup.js', import.meta.url), 'utf8')
    const catalogue = await readFile(new URL('../../lang/en/reader.php', import.meta.url), 'utf8')

    const table = runtime.slice(runtime.indexOf('const STRINGS = {'), runtime.indexOf('\n}\n', runtime.indexOf('const STRINGS = {')))
    const chrome = catalogue.slice(catalogue.indexOf("'chrome' => ["))

    const runtimeKeys = [...table.matchAll(/^\s{4}([a-z_]+): '((?:[^'\\]|\\.)*)',$/gm)].map((m) => [m[1], m[2]])
    const catalogueKeys = [...chrome.matchAll(/^\s{8}'([a-z_]+)' => '((?:[^'\\]|\\.)*)',$/gm)].map((m) => [m[1], m[2]])

    assert.ok(runtimeKeys.length > 10, 'the runtime table was found')
    assert.deepEqual(
        Object.fromEntries(runtimeKeys),
        Object.fromEntries(catalogueKeys),
        'a key or an English sentence differs between docup.js and lang/en/reader.php',
    )
})

// --------------------------------------------- §8.11.9, rel=canonical in the DOM

/*
 * RM-119 (B-61): the `Link` header carries the canonical URL, and the DOM must
 * too, or a crawler that ignores headers sees every serving alias as an
 * indexable copy.
 */
function canonicals(context) {
    return [...context.document.head.querySelectorAll('link[rel="canonical"]')].map((link) => link.getAttribute('href'))
}

test('§8.11.9: the runtime adds rel=canonical from the payload', async () => {
    const context = await run()

    assert.deepEqual(canonicals(context), ['https://demo.docs.test/en/v1/guide.html'])

    context.close()
})

test('§8.11.9: a generator canonical is updated in place, never duplicated', async () => {
    const context = await run({ head: '<link rel="canonical" href="https://elsewhere.example/guide.html">' })

    assert.deepEqual(canonicals(context), ['https://demo.docs.test/en/v1/guide.html'], 'one link, naming the canonical host')

    context.close()
})

test('§8.11.9: api_only sets it too, and off touches nothing', async () => {
    const apiOnly = await run({ data: payload({ chrome_mode: 'api_only' }) })

    assert.deepEqual(canonicals(apiOnly), ['https://demo.docs.test/en/v1/guide.html'])
    apiOnly.close()

    const off = await run({ head: '<link rel="canonical" href="https://elsewhere.example/">', data: payload({ chrome_mode: 'off' }) })

    assert.deepEqual(canonicals(off), ['https://elsewhere.example/'], '§8.15.7: the opt-out leaves the page as written')
    off.close()
})

test('§8.11.9: a canonical that is not an absolute http(s) URL is ignored', async () => {
    for (const canonical of ['javascript:alert(1)', '/relative/path', '', null]) {
        const context = await run({ data: payload({ canonical }) })

        assert.deepEqual(canonicals(context), [], `ignored: ${String(canonical)}`)
        context.close()
    }
})

/*
 * §8.14.7's logo and footer (RM-57, D1-05): an uploaded logo and a theme's
 * footer reach the payload, and these hold that the chrome draws them.
 */

/** A payload whose branding carries the given assets and chrome content. */
function branded({ assets = {}, footer = [] } = {}) {
    const base = payload()

    return payload({ branding: { ...base.branding, assets, chrome: { ...base.branding.chrome, footer } } })
}

/** The first element matching a selector in any of the runtime's closed roots. */
function inRoots(context, selector) {
    for (const root of context.shadows ?? []) {
        const found = root.querySelector(selector)

        if (found) {
            return found
        }
    }

    return null
}

const LOGO = {
    url: 'https://assets.docs.test/_/asset/' + 'b'.repeat(64) + '.svg',
    media_type: 'image/svg+xml',
    width: 120,
    height: 32,
    alt: 'Demo Docs',
}

test('§8.14.7: the logo is drawn as an <img> from the asset host, beside the name', async () => {
    const context = await run({ data: branded({ assets: { 'asset.logo': LOGO } }) })
    const logo = inRoots(context, '.brand img.logo')

    assert.ok(logo, 'the uploaded logo is drawn')
    assert.equal(logo.getAttribute('src'), LOGO.url)
    assert.equal(logo.getAttribute('width'), '120', 'its dimensions are reserved, so the bar does not shift')
    assert.equal(logo.getAttribute('height'), '32')
    assert.equal(logo.getAttribute('alt'), '', 'decorative: the name beside it is the text')
    assert.match(inRoots(context, '.brand').textContent, /Demo Docs/)

    context.close()
})

test('🛑 §8.14.7: a logo URL that is not http(s) or root-relative draws nothing', async () => {
    for (const url of ['javascript:alert(1)', 'data:image/svg+xml,<svg/>', '//evil.example/x.svg', '', null]) {
        const context = await run({ data: branded({ assets: { 'asset.logo': { ...LOGO, url } } }) })

        assert.equal(inRoots(context, '.brand img'), null, `no image for: ${String(url)}`)
        assert.match(inRoots(context, '.brand').textContent, /Demo Docs/, 'the name still is')
        context.close()
    }
})

test('§8.14.7: the footer is drawn in its own root at the end of the body', async () => {
    const footer = [
        { label: 'Project', links: [{ label: 'Source', href: 'https://git.example/demo' }, { label: 'Bad', href: 'javascript:alert(1)' }] },
        { label: 'Help', links: [{ label: 'Support', href: '/en/v1/support.html' }] },
    ]
    const context = await run({ body: MKDOCS, data: branded({ footer }) })
    const drawn = inRoots(context, 'footer.footer')

    assert.ok(drawn, 'the footer is drawn')
    assert.deepEqual([...drawn.querySelectorAll('.heading')].map((node) => node.textContent), ['Project', 'Help'])
    assert.deepEqual(
        [...drawn.querySelectorAll('a')].map((node) => node.getAttribute('href')),
        ['https://git.example/demo', '/en/v1/support.html'],
        '🛑 a javascript: link is dropped rather than drawn',
    )

    const hosts = [...context.document.body.children].filter((node) => node.tagName.toLowerCase().startsWith('docup-chrome'))

    assert.equal(hosts.length, 2, 'the bar and the footer are separate hosts')
    assert.equal(context.document.body.lastElementChild, hosts[1], 'the footer is last, after the document')

    context.close()
})

test('§8.14.7: a theme with no footer adds no host for one', async () => {
    const context = await run({ body: MKDOCS })
    const hosts = [...context.document.body.children].filter((node) => node.tagName.toLowerCase().startsWith('docup-chrome'))

    assert.equal(hosts.length, 1)
    assert.equal(inRoots(context, 'footer'), null)

    context.close()
})

test('🛑 RM-662 (§8.14.2): an uploaded font is registered with the document, and nothing else is', async () => {
    const data = payload()
    const font = '/_/theme/font/' + 'b'.repeat(64) + '.woff2'

    data.branding.theme.fonts = [
        { family: 'docup-font-018f0a0b0c0d0e0f', url: font },
        // Not DocUp's path: a payload must not make the page fetch elsewhere.
        { family: 'docup-font-0123456789abcdef', url: 'https://fonts.example.test/x.woff2' },
        // Not DocUp's family: it must not shadow one the documentation uses.
        { family: 'Body Font', url: '/_/theme/font/' + 'c'.repeat(64) + '.woff2' },
    ]

    // jsdom has no FontFace or document.fonts; these record what a browser would load.
    const before = `window.__fonts = []
window.FontFace = function (family, source, descriptors) { this.family = family; this.source = source; this.descriptors = descriptors }
Object.defineProperty(document, 'fonts', { value: { add: (face) => window.__fonts.push(face) } })`

    const context = await run({ data, before })

    assert.deepEqual(
        // Through JSON: the arrays are the page's, from another realm.
        JSON.parse(JSON.stringify(context.window.__fonts.map((face) => [face.family, face.source, face.descriptors.display]))),
        [['docup-font-018f0a0b0c0d0e0f', 'url("' + font + '") format("woff2")', 'swap']],
        'the chrome named a font nothing defined, or defined one it should not have',
    )

    context.close()
})
