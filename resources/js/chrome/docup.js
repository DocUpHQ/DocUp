// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/*
 * 🛑 §8.15's reader chrome: the runtime every injected documentation page loads.
 *
 * This file is served, as authored, at §8.15.1's stable non-content-hashed path
 * `/_/addons/docup.js` by App\Http\Controllers\Serving\ChromeLoaderController,
 * whose docblock records why there is no bundler between this source and the
 * reader.
 *
 * ## What it does
 *
 * 1. Reads `<meta name="docup" content="b=<build_uuid>">` — §8.15.1 permits that
 *    and nothing else in the artifact, so this is the whole of what the page can
 *    tell us.
 * 2. Fetches `GET /_/addons?path=<this document's path>` — §8.15.2 makes that
 *    endpoint the single source of every request-scoped fact.
 * 3. Renders chrome inside a 🛑 **closed shadow root** (§8.15.5).
 * 4. Rewrites `/_/x/…` cross-references in the document (§8.7.17), leaving the
 *    server's 302 as the no-JavaScript path.
 * 5. Takes over the generator's own search control where configured (§8.15.12).
 *
 * ## 🛑 The isolation argument, which is §18.11
 *
 * §8.15.5: "Chrome MUST render inside a **closed shadow root**, so tenant CSS,
 * documentation CSS and a project's own theme cannot restyle, hide or overlay
 * the version switcher, search modal or authentication state."
 *
 * §18.11 lists the four ways that could fail and names the mitigation: "Chrome
 * explicitly resets inheritable properties and re-declares its own token values
 * inside the shadow root. Cost is CSS volume, not architecture." All four are
 * answered here:
 *
 * - **`::part`** — nothing in the shadow tree carries a `part` attribute, so the
 *   document has no selector that reaches inside. A closed root also refuses
 *   `::part` in practice, but the absence is the control: adding one part would
 *   open exactly one hole and look harmless.
 * - **Inherited custom properties** — a documentation page may define
 *   `--docup-color-surface-page` on `:root` and it would inherit through the
 *   shadow boundary. So chrome does **not** read its tokens from the document:
 *   {@link hostTokens} re-declares every token from the payload on `:host` with
 *   `!important`, which is the inner tree and therefore wins (CSS Scoping §3.4).
 * - **`!important` on inheritable properties** — `color`, `font`, `direction`,
 *   `visibility`, `line-height` and the rest inherit from the host element,
 *   where a documentation selector CAN match. {@link RESET} declares every one
 *   of them on `:host` with `!important`; for the host element, an important
 *   declaration in the shadow tree beats an important declaration in the
 *   document, which is the only reason this works and is why the `!important` is
 *   not decoration.
 * - **DOM traversal** — `mode: 'closed'`, so `element.shadowRoot` is `null` for
 *   every script in the page. Nothing is exposed on `window`, nothing is stored
 *   on the element, and the root is held in a module-scoped `WeakMap` that no
 *   page script can reach.
 *
 * 🛑 **Not an iframe** (§8.15.5: "Iframed chrome MUST NOT be used (clickjacking,
 * keyboard traps)").
 *
 * ## What is deliberately absent
 *
 * §4.2 puts visual diff, file-tree diff, link previews and hotkeys permanently
 * out of scope, and §8.14.8 puts tenant JavaScript at any scope below
 * installation permanently out of scope. There is no extension point here, by
 * design: this file evaluates nothing it did not ship with, and every string it
 * puts in the DOM goes in as `textContent` or through the one allowlisted
 * fragment parser ({@link setAnnouncement}).
 */

/*
 * 🛑 Everything below is inside this function. The tag that loads the file has no
 * `type="module"`, so at the top level each `const` and `function` here would
 * belong to every script on the documentation page: a page could read
 * {@link roots}, {@link CSS} would hide the browser's own `window.CSS`, and a page with a
 * `const el` of its own would stop this file from running at all (RM-475).
 */
;(() => {
'use strict'

const TAG = 'docup-chrome'
const PAYLOAD_PATH = '/_/addons'
const XREF_PREFIX = '/_/x/'

/*
 * 🛑 The shadow roots, held where no page script can read them.
 *
 * A `WeakMap` in this function's scope and nothing on the element. Storing the root as a
 * property — `this._root` — would undo `mode: 'closed'` completely: a
 * documentation script could read it, query inside it and hide the switcher,
 * which is the attack §8.15.5 exists to stop. Nothing is returned and nothing is
 * assigned to `window`, so this binding is unreachable from outside.
 */
const roots = new WeakMap()

/*
 * 🛑 Every inheritable CSS property chrome depends on, reset on `:host`.
 *
 * §18.11's consequence column in one constant. Each of these inherits from the
 * host element, which is in the document's tree and therefore matchable by a
 * documentation selector — `* { font-family: Comic Sans !important }` is a real
 * thing real stylesheets do. An important declaration here beats an important
 * declaration there, because the host element's cascade prefers the inner tree
 * at equal importance (CSS Scoping §3.4).
 *
 * `direction` and `unicode-bidi` are reset to `inherit` rather than to a value,
 * because §8.15.8 requires RTL support and the document's own direction is the
 * right answer — see {@link applyDirection}, which copies it onto the host
 * deliberately instead of letting an arbitrary selector decide it.
 *
 * 🛑 This list is asserted by tests/Js/chrome-isolation.test.mjs, which fails if
 * a property is dropped. It is the test for §17's exit criterion "A
 * documentation page's CSS with `!important` cannot restyle or hide the version
 * switcher", together with the closed root itself.
 */
const RESET = [
    /*
     * 🛑 `all` FIRST, and the order inside this block is the mechanism.
     *
     * `all: initial` resets every property the host could have inherited in one
     * declaration — which is the only way to be complete, because the list of
     * inheritable properties grows with every CSS release and a hand-kept list
     * is a list that is out of date. Everything after it is a later declaration
     * of the same importance in the same block, so it wins: this is a reset
     * followed by chrome's own values, not a reset that undoes them.
     *
     * 🛑 Putting it last — which the first draft of this file did — would have
     * wiped every declaration below it and left chrome with `display: inline`
     * and no colour. CSS's own definition of `all` is the other half of why the
     * explicit entries are still needed: it excludes `direction` and
     * `unicode-bidi`, which §8.15.8's RTL support turns on.
     */
    ['all', 'initial'],
    ['display', 'block'],
    ['visibility', 'visible'],
    ['opacity', '1'],
    ['color', 'var(--docup-color-text-primary)'],
    ['font-family', 'var(--docup-font-body)'],
    ['font-size', 'var(--docup-font-size-root)'],
    ['font-style', 'normal'],
    ['font-weight', '400'],
    ['font-variant', 'normal'],
    ['font-stretch', 'normal'],
    ['letter-spacing', 'normal'],
    ['line-height', 'var(--docup-font-line-height-body)'],
    ['text-align', 'start'],
    ['text-transform', 'none'],
    ['text-indent', '0'],
    ['text-shadow', 'none'],
    ['white-space', 'normal'],
    ['word-spacing', 'normal'],
    ['word-break', 'normal'],
    ['overflow-wrap', 'normal'],
    ['list-style', 'none'],
    ['cursor', 'auto'],
    ['pointer-events', 'auto'],
    ['border-collapse', 'separate'],
    ['caption-side', 'top'],
    ['empty-cells', 'show'],
    ['quotes', 'auto'],
    ['tab-size', '4'],
    ['hyphens', 'manual'],
    ['writing-mode', 'horizontal-tb'],
    ['color-scheme', 'light dark'],
    ['contain', 'style'],
    ['isolation', 'isolate'],
]

/*
 * 🛑 The chrome stylesheet, inside the shadow root.
 *
 * Plain CSS in a template literal rather than a `.css` file, because the shadow
 * root does not see the document's stylesheets and this runtime is one served
 * file (see the loader controller for why). `resources/css/chrome.css` is the
 * other half of §8.14.4's one bundle — it styles the §8.14.14 reference page,
 * which is a whole document; this styles the chrome inside the shadow root.
 *
 * Every colour, length and family is a `var(--docup-*)`. The values come from
 * `:host` ({@link hostTokens}), never from the document, which is the second
 * half of §18.11's answer.
 */
const CSS = `
:host {
${RESET.map(([property, value]) => `  ${property}: ${value} !important;`).join('\n')}
  direction: inherit !important;
  unicode-bidi: isolate !important;
  position: relative !important;
  z-index: 2147483647 !important;
}

* { box-sizing: border-box; margin: 0; }

.bar {
  position: relative;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: calc(var(--docup-space-unit) * 2);
  padding: calc(var(--docup-space-unit) * 2) calc(var(--docup-space-unit) * 4);
  background: var(--docup-color-surface-raised);
  color: var(--docup-color-text-primary);
  border-block-end: var(--docup-border-width) solid var(--docup-color-border-subtle);
  font-size: calc(var(--docup-font-size-root) * 0.875);
}

.brand {
  display: inline-flex;
  align-items: center;
  gap: calc(var(--docup-space-unit) * 2);
  font-weight: var(--docup-font-weight-heading);
}

/* §8.14.7's logo: bounded to the bar, its own aspect ratio kept. */
.brand .logo { max-block-size: 2em; inline-size: auto; }

/* §8.14.7's footer, in its own root at the end of <body> (D1-05). */
.footer {
  display: flex;
  flex-wrap: wrap;
  gap: calc(var(--docup-space-unit) * 8);
  padding: calc(var(--docup-space-unit) * 6) calc(var(--docup-space-unit) * 4);
  background: var(--docup-color-surface-raised);
  color: var(--docup-color-text-primary);
  border-block-start: var(--docup-border-width) solid var(--docup-color-border-subtle);
  font-size: calc(var(--docup-font-size-root) * 0.875);
}

.footer .heading { font-size: inherit; margin: 0 0 calc(var(--docup-space-unit) * 2); font-weight: var(--docup-font-weight-heading); }
.footer ul { list-style: none; margin: 0; padding: 0; }
.footer li { margin-block: var(--docup-space-unit); }
.spacer { flex: 1 1 auto; }

button, .control {
  font: inherit;
  color: var(--docup-color-text-primary);
  background: var(--docup-color-surface-page);
  border: var(--docup-border-width) solid var(--docup-color-border-strong);
  border-radius: var(--docup-radius-small);
  padding: calc(var(--docup-space-unit) * 1) calc(var(--docup-space-unit) * 2);
  cursor: pointer;
}

/*
 * 🛑 A visible focus indicator on everything focusable, using the token the
 * §8.14.5 contrast gate judges against both surfaces. WCAG 2.2 SC 2.4.11 and
 * 1.4.11 make it a requirement rather than a preference, and the gate is what
 * makes the ring actually visible rather than merely present.
 */
:focus-visible {
  outline: 2px solid var(--docup-color-focus-ring);
  outline-offset: 2px;
}

[hidden] { display: none !important; }

/*
 * Placed against the bar's end, not against its own button. The button sits at
 * that end, so a list that started where the button does ran off the page and
 * made every page scroll sideways (§9.5.1, WCAG 1.4.10).
 */
.listbox {
  position: absolute;
  inset-inline-end: calc(var(--docup-space-unit) * 4);
  max-inline-size: calc(100% - var(--docup-space-unit) * 8);
  margin-block-start: calc(var(--docup-space-unit) * 1);
  min-inline-size: 12rem;
  max-block-size: 60vh;
  overflow-y: auto;
  padding: calc(var(--docup-space-unit) * 1);
  background: var(--docup-color-surface-page);
  color: var(--docup-color-text-primary);
  border: var(--docup-border-width) solid var(--docup-color-border-strong);
  border-radius: var(--docup-radius-medium);
  list-style: none;
}

.option {
  display: flex;
  align-items: baseline;
  gap: calc(var(--docup-space-unit) * 2);
  padding: calc(var(--docup-space-unit) * 1) calc(var(--docup-space-unit) * 2);
  border-radius: var(--docup-radius-small);
  color: var(--docup-color-text-link);
  text-decoration: none;
  cursor: pointer;
}

.option[aria-selected='true'], .option.active {
  background: var(--docup-color-brand-primary);
  color: var(--docup-color-brand-on-primary);
}

.option .note {
  color: var(--docup-color-text-secondary);
  font-size: 0.875em;
}

.option[aria-selected='true'] .note, .option.active .note {
  color: var(--docup-color-brand-on-primary);
}

.banners { display: flex; flex-direction: column; }

.banner {
  padding: calc(var(--docup-space-unit) * 2) calc(var(--docup-space-unit) * 4);
  border-block-end: var(--docup-border-width) solid var(--docup-color-border-subtle);
  background: var(--docup-color-surface-sunken);
  color: var(--docup-color-text-primary);
  font-size: calc(var(--docup-font-size-root) * 0.875);
}

.banner[data-tone='warning'] { border-inline-start: 4px solid var(--docup-color-state-warning); }
.banner[data-tone='danger'] { border-inline-start: 4px solid var(--docup-color-state-danger); }
.banner[data-tone='success'] { border-inline-start: 4px solid var(--docup-color-state-success); }
.banner[data-tone='notice'] { border-inline-start: 4px solid var(--docup-color-brand-accent); }
.banner a { color: var(--docup-color-text-link); }

.announcement { background: var(--docup-color-surface-sunken); }
.announcement code {
  background: var(--docup-color-code-surface);
  color: var(--docup-color-code-text);
  font-family: var(--docup-font-mono);
}

/* §8.15.5's search modal. Top layer via popover, so no documentation z-index
 * can paint over it — see {@link SearchModal}. */
.modal {
  inline-size: min(40rem, 92vw);
  padding: calc(var(--docup-space-unit) * 4);
  background: var(--docup-color-surface-page);
  color: var(--docup-color-text-primary);
  border: var(--docup-border-width) solid var(--docup-color-border-strong);
  border-radius: var(--docup-radius-medium);
}

.modal::backdrop { background: rgb(0 0 0 / 45%); }

.modal input {
  inline-size: 100%;
  font: inherit;
  padding: calc(var(--docup-space-unit) * 2);
  color: var(--docup-color-text-primary);
  background: var(--docup-color-surface-page);
  border: var(--docup-border-width) solid var(--docup-color-border-strong);
  border-radius: var(--docup-radius-small);
}

.results { list-style: none; padding: 0; margin-block-start: calc(var(--docup-space-unit) * 2); }

/*
 * §8.16.10's results are three lines rather than one, so a search option stacks
 * where a version option sits on a baseline.
 */
.results .option {
  display: grid;
  gap: calc(var(--docup-space-unit) * 0.5);
  padding-block: calc(var(--docup-space-unit) * 2);
}

.results .option .title { font-weight: 600; }

.results .option .excerpt {
  color: var(--docup-color-text-secondary);
  font-size: 0.875em;
}

.results .option[aria-selected='true'] .excerpt,
.results .option.active .excerpt { color: var(--docup-color-brand-on-primary); }

/*
 * 🛑 The marked run of a match is bold and underlined, and has no colour of its
 * own. §8.14.5's gate judges the text against the plain background and against
 * the selected option's brand fill, for every theme. A tint behind the text
 * would be a third background that nothing judges: the one that used to be here
 * took the default theme to 3.2:1.
 */
.results mark {
  background: none;
  color: inherit;
  font-weight: 700;
  text-decoration: underline;
  text-decoration-thickness: 2px;
}

.status {
  margin-block-start: calc(var(--docup-space-unit) * 2);
  color: var(--docup-color-text-secondary);
  font-size: 0.875em;
}

/*
 * The visually-hidden pattern, for the live region, the skip button until it
 * has the focus, and the place it leads to. 'clip-path' rather than 'display: none', because a hidden element is not
 * announced and a live region that is not announced is decoration.
 */
.sr, .skip:not(:focus) {
  position: absolute;
  inline-size: 1px;
  block-size: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}

/* Over the bar rather than above it, so showing it moves nothing. */
.skip:focus {
  position: absolute;
  inset-block-start: calc(var(--docup-space-unit) * 1);
  inset-inline-start: calc(var(--docup-space-unit) * 4);
  z-index: 1;
}

/*
 * §8.17.7's "was this page helpful", in its own closed root at the END of the
 * document (see renderFeedback). Deliberately in flow rather than fixed: a bar
 * pinned over the content is the widget shape readers resent most, and the
 * question only means anything to somebody who reached the end of the page.
 */
.feedback {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: calc(var(--docup-space-unit) * 2);
  padding: calc(var(--docup-space-unit) * 3) calc(var(--docup-space-unit) * 4);
  background: var(--docup-color-surface-sunken);
  color: var(--docup-color-text-primary);
  border-block-start: var(--docup-border-width) solid var(--docup-color-border-subtle);
  font-size: calc(var(--docup-font-size-root) * 0.875);
}

.feedback .question { font-weight: var(--docup-font-weight-heading); }
.feedback .outcome { color: var(--docup-color-text-secondary); }

/*
 * 🛑 §8.15.8: "Chrome MUST honour 'prefers-reduced-motion'."
 *
 * Expressed as the default having no animation at all and motion being added
 * only when it is NOT reduced. Written the other way round — transitions by
 * default, suppressed in the query — a property added later gets animation for
 * free and nobody notices, which is how this requirement decays.
 *
 * 'motion.allow' is a token too (§8.14.1): an operator may switch chrome
 * motion off for everybody, and a reader's own setting always wins because this
 * query cannot be overridden by one.
 */
@media (prefers-reduced-motion: no-preference) {
  :host([data-motion='allow']) .listbox,
  :host([data-motion='allow']) .modal {
    transition: opacity 120ms ease-out;
  }
}
`

/** The two tags §8.15.1 injects are the only contract with the page. */
function buildId() {
    const meta = document.querySelector('meta[name="docup"]')
    const content = meta ? meta.getAttribute('content') : null

    if (!content) {
        return null
    }

    // `b=<uuid>` and nothing else, per §8.15.1.
    const match = /^b=([0-9a-fA-F-]{36})$/.exec(content.trim())

    return match ? match[1] : null
}

/**
 * Fetch §8.15.2's payload for the document being read.
 *
 * 🛑 `credentials: 'same-origin'` is the default and is load-bearing: §8.15.2
 * requires the payload to be "authorised identically to the HTML", which means
 * the reader's `__Host-` grant cookie has to travel. The URL is origin-relative
 * for the same reason — a configured host would be cross-origin on a custom
 * domain and would carry no cookie at all.
 */
async function fetchPayload() {
    const url = PAYLOAD_PATH + '?path=' + encodeURIComponent(location.pathname)
    const response = await fetch(url, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    })

    if (!response.ok) {
        return null
    }

    return response.json()
}

/**
 * 🛑 Every token re-declared on `:host`, from the payload.
 *
 * This is §18.11's "re-declares its own token values inside the shadow root".
 * A documentation page that defines `--docup-color-surface-page: red` on
 * `:root` cannot reach chrome, because chrome never reads the inherited value:
 * the property is set again here, in the inner tree, with `!important`.
 *
 * 🛑 The value is validated before it is written. The payload is DocUp's own
 * JSON over the reader's own origin, so this is not the primary defence —
 * §8.14.2's grammar is, and it refuses `url()`, `var()` and the rest at the
 * point of authoring. But a custom property is one of the few places a CSS
 * value reaches a browser's parser without passing a property-specific grammar,
 * so the shape is checked again at the point of use: belt and braces across a
 * trust boundary that a later release might move.
 */
function hostTokens(tokens, scheme) {
    const declarations = []

    for (const [name, pair] of Object.entries(tokens || {})) {
        /*
         * 🛑 RM-701: a token that is words, not CSS, is never declared. The
         * chrome reads `brand.name` as text; written into this one rule, an
         * apostrophe in "O'Reilly" opened a string that swallowed the next
         * declaration, and the page background colour was lost.
         */
        if (TEXT_TOKENS.has(name)) {
            continue
        }

        const value = scheme === 'dark' ? (pair.dark ?? pair.light) : (pair.light ?? pair.dark)

        if (typeof value !== 'string' || !safeTokenValue(value)) {
            continue
        }

        declarations.push('--docup-' + name.replace(/\./g, '-') + ': ' + value + ' !important;')
    }

    return ':host {\n  ' + declarations.join('\n  ') + '\n}'
}

/** The tokens whose value is text the chrome shows, never a CSS value (RM-701). */
const TEXT_TOKENS = new Set(['brand.name', 'banner.text', 'security.frame-ancestors'])

/** Whether every quote is closed and every bracket matched, outside quotes. */
function balanced(value) {
    const stack = []
    let quote = null

    for (const character of value) {
        if (quote !== null) {
            if (character === quote) {
                quote = null
            }

            continue
        }

        if (character === '"' || character === "'") {
            quote = character
        } else if (character === '(' || character === '[') {
            stack.push(character === '(' ? ')' : ']')
        } else if (character === ')' || character === ']') {
            if (stack.pop() !== character) {
                return false
            }
        }
    }

    return quote === null && stack.length === 0
}

/**
 * Whether a token value may be written into a stylesheet.
 *
 * 🛑 A denylist of the characters that change a declaration's meaning, not an
 * allowlist of the ten §8.14.2 grammars: this runs in the browser and
 * re-implementing ten grammars here would be a second implementation of the one
 * §8.14.2 insists is the single parse site. What it refuses is anything that
 * could escape the declaration — a brace, a semicolon, an `@`, a comment
 * delimiter — and anything that could reach the network, which is the
 * `url()`/`image-set()` family. §8.14.10's `img-src` kills the exfiltration
 * channel at the header; this closes the authoring channel.
 */
function safeTokenValue(value) {
    if (value.length > 512) {
        return false
    }

    // RM-701: an unbalanced quote or bracket carries into the next declaration.
    if (!balanced(value)) {
        return false
    }

    if (/[{};@\\]|\/\*|\*\//.test(value)) {
        return false
    }

    return !/\b(url|image-set|src|element|expression)\s*\(/i.test(value)
}

/**
 * 🛑 §8.15.8: "reconcile `prefers-colour-scheme` with the project's colour-scheme
 * default".
 *
 * Reconciled rather than chosen: `scheme.default` of `light` or `dark` is the
 * project stating what its documentation looks like, and `system` is the project
 * deferring to the reader. So the reader's preference is consulted exactly when
 * the project said to consult it — which is what "reconcile" means, and is also
 * the only reading under which a project that ships a dark-only theme gets what
 * it asked for.
 */
function resolveScheme(payload) {
    const configured = payload?.branding?.scheme?.default ?? 'system'

    if (configured === 'light' || configured === 'dark') {
        return configured
    }

    return window.matchMedia?.('(prefers-color-scheme: dark)')?.matches ? 'dark' : 'light'
}

/**
 * 🛑 §8.15.8: "MUST support RTL."
 *
 * The document's own direction, copied onto the host rather than inherited.
 * Inheriting would be correct until a documentation stylesheet set `direction`
 * on a wrapper element — and chrome sits inside `<body>`, so a wrapper is
 * exactly where it would sit. Copying from `<html>` is reading the one place
 * the language of the document is actually declared.
 *
 * The CSS is written in logical properties throughout (`inset-inline-start`,
 * `border-inline-start`, `margin-block-start`), so the direction is the whole
 * of the RTL support: no mirrored stylesheet, nothing to keep in step.
 */
function applyDirection(host) {
    const root = document.documentElement
    const explicit = root.getAttribute('dir')

    if (explicit === 'rtl' || explicit === 'ltr' || explicit === 'auto') {
        host.setAttribute('dir', explicit)

        return
    }

    /*
     * No `dir` on the document. The language is the next best evidence, and the
     * list is the right-to-left scripts a documentation site plausibly uses.
     * Guessing from content is not attempted: `dir="auto"` exists for that and
     * chrome's own text is not the document's.
     */
    const lang = (root.getAttribute('lang') || '').toLowerCase()
    const rtl = ['ar', 'he', 'fa', 'ur', 'ps', 'sd', 'ug', 'yi', 'dv', 'ckb']
    const base = lang.split('-')[0]

    host.setAttribute('dir', rtl.includes(base) ? 'rtl' : 'ltr')
}

/** A node with text, never markup. */
function el(tag, attributes = {}, text = null) {
    const node = document.createElement(tag)

    for (const [name, value] of Object.entries(attributes)) {
        if (value !== null && value !== false && value !== undefined) {
            node.setAttribute(name, value === true ? '' : String(value))
        }
    }

    if (text !== null) {
        node.textContent = text
    }

    return node
}

/**
 * 🛑 §8.16.10's result highlighting, rendered as nodes and never as markup.
 *
 * The server sends `[{text, mark}, …]` rather than offsets or an HTML string,
 * and this function is the whole reason that shape was chosen:
 *
 * - **Not offsets.** PHP counts code points and JavaScript counts UTF-16 code
 *   units, so an offset of 12 is two different positions in the two languages
 *   — and the disagreement appears only for readers whose language has
 *   characters outside the BMP, which is the worst possible population to
 *   break for.
 * - **Not markup.** A pre-escaped HTML string in a field called `excerpt` moves
 *   an escaping obligation into something that looks like text. §8.14.8 forbids
 *   raw-HTML assignment in this runtime and `chrome-isolation.test.mjs`
 *   enforces that on the file's own source, so there is no mechanism here that
 *   could render a segment as markup: a document that names itself
 *   `<img onerror>` is a title with angle brackets in it.
 *
 * A `mark` segment becomes a real `<mark>`, which carries its own semantics for
 * a screen reader rather than being a span with a background colour.
 *
 * @param segments the server's segment list, or anything else
 * @param fallback plain text to use when there are no segments — the
 *                 additive-contract path (§8.1.11): an older payload with no
 *                 `highlight` field still renders its `excerpt`
 */
function segments(list, fallback = '') {
    if (!Array.isArray(list) || list.length === 0) {
        return fallback === '' ? [] : [document.createTextNode(String(fallback))]
    }

    const nodes = []

    for (const segment of list) {
        const text = String(segment?.text ?? '')

        if (text === '') {
            continue
        }

        nodes.push(segment?.mark === true ? el('mark', {}, text) : document.createTextNode(text))
    }

    return nodes
}

/**
 * 🛑 §8.14.3's announcement: the only markup in the whole payload, and it is
 * DocUp's own output rather than a tenant's input.
 *
 * `App\Branding\Chrome\InlineMarkup` parsed the tenant's value with a real
 * HTML5 parser and re-serialised it from a five-element allowlist, so what
 * arrives here has already been through the control. It is still parsed here
 * rather than assigned, and still filtered to the same five elements, because
 * 🛑 the trust boundary is the network: this runtime executes on a page where a
 * service worker or a proxy could have altered the response, and "the server
 * already checked" is the assumption every XSS in a single-page application is
 * built on.
 */
function setAnnouncement(container, markup) {
    const allowed = new Set(['EM', 'STRONG', 'CODE', 'A', 'BR'])
    const template = document.createElement('template')

    template.innerHTML = String(markup)

    const copy = (source, target) => {
        for (const child of Array.from(source.childNodes)) {
            if (child.nodeType === Node.TEXT_NODE) {
                target.appendChild(document.createTextNode(child.nodeValue))

                continue
            }

            if (child.nodeType !== Node.ELEMENT_NODE || !allowed.has(child.tagName)) {
                // Not refused: unwrapped. The reader keeps the words.
                copy(child, target)

                continue
            }

            const node = document.createElement(child.tagName.toLowerCase())

            if (child.tagName === 'A') {
                const href = child.getAttribute('href') || ''

                /*
                 * 🛑 A fragment, a site path or an http(s) URL, by the rule
                 * the navigation and the footer use, and `rel` set by us. A
                 * `javascript:` href is the one thing an allowlisted `<a>` can
                 * still do, and it survives every element filter. An `http:`
                 * link was accepted on save and then rendered as words with
                 * nothing to select (RM-799, B29-13).
                 */
                const safe = href.startsWith('#') ? href : safeAssetUrl(href)

                if (safe !== null) {
                    node.setAttribute('href', safe)
                    node.setAttribute('rel', 'noopener nofollow')
                }
            }

            copy(child, node)
            target.appendChild(node)
        }
    }

    container.replaceChildren()
    copy(template.content, container)
}

/**
 * §8.6.5's version switcher.
 *
 * 🛑 A **button plus listbox**, not a combobox: the reader is choosing from a
 * known list rather than filtering it, and ARIA's combobox pattern is for a
 * control with a text input. §8.15.8 asks for the combobox pattern for
 * "search-as-you-type" specifically, which is {@link SearchModal}.
 *
 * Keyboard behaviour, all of it required by §8.15.8 ("Escape closes, focus
 * returns, no trap"):
 *
 * - `Enter`, `Space`, `ArrowDown`, `ArrowUp` open the list and move into it.
 * - `ArrowDown`/`ArrowUp` move, `Home`/`End` jump, both wrapping.
 * - `Escape` closes **and returns focus to the button**.
 * - `Tab` closes and lets the browser move on — 🛑 no trap. A menu that trapped
 *   Tab would strand a keyboard reader inside DocUp's chrome on somebody else's
 *   documentation, which is worse than the menu not working.
 */
class VersionSwitcher {
    /**
     * @param {object} payload the addons payload
     * @param {{id: string, option: string, name: string, marker: string, items: Array<{label: string, href: string, current: boolean, note: string|null}>}} [list]
     *        what to choose from; the project's versions unless another list is given,
     *        which is how §8.2.5's collection members share this control's keyboard rules
     */
    constructor(payload, list = VersionSwitcher.versionsOf(payload)) {
        this.versions = list.items
        this.current = this.versions.find((item) => item.current)
        this.open = false
        this.index = -1

        const label = this.current ? this.current.label : list.name

        this.button = el(
            'button',
            {
                type: 'button',
                'aria-expanded': 'false',
                'aria-haspopup': 'listbox',
                'aria-controls': list.id,
                // "latest" on its own does not say what the button changes.
                ...(this.current ? { 'aria-label': `${list.name}: ${label}` } : {}),
                [list.marker]: '',
            },
            label,
        )

        this.list = el('ul', { id: list.id, role: 'listbox', 'aria-label': list.name, class: 'listbox', hidden: true })
        this.options = this.versions.map((item, position) => {
            const option = el('li', {
                role: 'option',
                id: list.option + position,
                class: 'option',
                'aria-selected': item.current ? 'true' : 'false',
                'data-href': item.href,
            })

            option.appendChild(el('span', {}, item.label))

            if (item.note) {
                option.appendChild(el('span', { class: 'note' }, item.note))
            }

            option.addEventListener('click', () => this.choose(position))

            return option
        })

        for (const option of this.options) {
            this.list.appendChild(option)
        }

        this.wrapper = el('div', { class: 'control-group' })
        this.wrapper.append(this.button, this.list)

        this.button.addEventListener('click', () => this.toggle())
        this.button.addEventListener('keydown', (event) => this.onButtonKey(event))
        this.list.addEventListener('keydown', (event) => this.onListKey(event))

        /*
         * 🛑 RM-700 (§8.15.8): a list opened by a click, a tap or a screen
         * reader's activate keeps the focus on the button, so the list's own
         * keys never ran: Escape did nothing and the list stayed over the
         * page. It now closes when the focus leaves it, and on a press
         * anywhere else. A press inside is marked here first, because the
         * document's listener cannot see into a closed shadow root.
         */
        this.wrapper.addEventListener('focusout', (event) => {
            if (this.open && !this.wrapper.contains(event.relatedTarget)) {
                this.toggle(false)
            }
        })
        this.wrapper.addEventListener('pointerdown', () => {
            this.pressedInside = true
        })
        this.button.ownerDocument.addEventListener('pointerdown', () => {
            if (this.open && !this.pressedInside) {
                this.toggle(false)
            }

            this.pressedInside = false
        })
    }

    /** The project's versions, as the switcher lists them. */
    static versionsOf(payload) {
        const versions = payload?.flyout?.versions ?? []
        /*
         * A translation is a version with the same slug (§8.6.12), so a list
         * holding `v1` in English and in Japanese named both `v1`. The
         * language is added only when there is more than one to tell apart.
         */
        const languages = new Set(versions.map((version) => version.language))

        return {
            id: 'docup-versions',
            option: 'docup-version-',
            name: t(payload, 'version'),
            marker: 'data-docup-switcher',
            items: versions.map((version) => ({
                label: languages.size > 1 ? `${version.slug} (${version.language})` : version.slug,
                href: version.href,
                current: version.current === true,
                /*
                 * 🛑 §8.6.11: "when a reader switches version and the page is
                 * absent, the flyout MUST say so from the per-build file manifest
                 * rather than delivering a bare 404." Said in the option itself,
                 * because a reader deciding where to go needs it before the click
                 * and not after. In the documentation's language, as every chrome
                 * string is (§9.5.3; RM-786, B40-12).
                 */
                note: !version.page_exists ? t(payload, 'version_page_absent') : version.channel || null,
            })),
        }
    }

    /**
     * §8.2.5's collection: its parent and members, or null when the project is
     * in none or no other member is listed. Each member was decided for an
     * anonymous reader on the server (RM-495), so the list is not filtered here.
     */
    static collectionOf(payload) {
        const collection = payload?.flyout?.collection
        const members = collection?.members ?? []

        if (members.length < 2) {
            return null
        }

        return {
            id: 'docup-collection',
            option: 'docup-collection-',
            name: String(collection.name ?? t(payload, 'collection')),
            marker: 'data-docup-collection',
            items: members.map((member) => ({
                label: String(member.name),
                href: member.href,
                current: member.current === true,
                note: null,
            })),
        }
    }

    get node() {
        return this.wrapper
    }

    toggle(force) {
        this.open = force === undefined ? !this.open : force
        this.list.hidden = !this.open
        this.button.setAttribute('aria-expanded', this.open ? 'true' : 'false')

        if (!this.open) {
            this.highlight(-1)
        }
    }

    onButtonKey(event) {
        // RM-700: the list opened by a click closes from its button, as from itself.
        if (this.open && event.key === 'Escape') {
            event.preventDefault()
            this.toggle(false)

            return
        }

        if (this.open && event.key === 'Tab') {
            this.toggle(false)

            return
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === 'Enter' || event.key === ' ') {
            event.preventDefault()
            this.toggle(true)
            this.highlight(event.key === 'ArrowUp' ? this.options.length - 1 : 0)
        }
    }

    onListKey(event) {
        if (event.key === 'Escape') {
            event.preventDefault()
            this.toggle(false)
            // 🛑 §8.15.8: "focus returns".
            this.button.focus()

            return
        }

        if (event.key === 'Tab') {
            // 🛑 No trap. Close and let the browser do what Tab does.
            this.toggle(false)

            return
        }

        const last = this.options.length - 1

        if (event.key === 'ArrowDown') {
            event.preventDefault()
            this.highlight(this.index >= last ? 0 : this.index + 1)
        } else if (event.key === 'ArrowUp') {
            event.preventDefault()
            this.highlight(this.index <= 0 ? last : this.index - 1)
        } else if (event.key === 'Home') {
            event.preventDefault()
            this.highlight(0)
        } else if (event.key === 'End') {
            event.preventDefault()
            this.highlight(last)
        } else if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault()
            this.choose(this.index)
        }
    }

    highlight(index) {
        this.index = index

        for (const [position, option] of this.options.entries()) {
            const active = position === index

            option.classList.toggle('active', active)
            option.setAttribute('tabindex', active ? '0' : '-1')

            if (active) {
                option.focus()
            }
        }
    }

    choose(index) {
        const version = this.versions[index]

        if (version) {
            location.assign(version.href)
        }
    }
}

/**
 * §8.15.6's search-as-you-type control, as 🛑 ARIA's combobox pattern.
 *
 * §8.15.8: "The search-as-you-type control MUST implement the ARIA combobox
 * pattern with announced result counts." So:
 *
 * - the input is `role="combobox"` with `aria-expanded`, `aria-controls` and
 *   `aria-autocomplete="list"`;
 * - the results are a `listbox` of `option`s;
 * - the active option is named by `aria-activedescendant` and 🛑 **focus stays in
 *   the input**, which is what the pattern requires and what lets a reader keep
 *   typing while moving through results;
 * - the count goes into an `aria-live="polite"` region, which is the "announced
 *   result counts" half.
 *
 * 🛑 **`popover`, so the modal is in the browser's top layer.** §8.15.5 requires
 * that documentation CSS cannot "overlay" chrome, and a z-index — even
 * 2147483647 — can be matched by a documentation element that paints later. The
 * top layer is outside the page's stacking contexts entirely, so nothing in the
 * document can be painted above it. That is the strongest answer CSS has, and it
 * is why the modal is a popover rather than a positioned `<div>`.
 *
 * 🛑 Escape closes it and focus returns to whatever opened it — §17's exit
 * criterion for this phase, and asserted by
 * tests/Js/chrome-keyboard.test.mjs.
 */
class SearchModal {
    /**
     * 🛑 How long a reader must pause before a request goes out.
     *
     * §8.16.6 budgets the filtered match at p95 80 ms *per query*, and a
     * request per keystroke turns "docker compose" into fifteen of them — each
     * one authorising every version of every reachable project before the
     * engine is asked anything. 150 ms is below the ~200 ms at which a pause
     * starts to feel like waiting and above a touch-typist's inter-key gap, so
     * a word costs one query rather than its length.
     */
    static DEBOUNCE_MS = 150

    constructor(payload) {
        this.config = payload?.search ?? { enabled: false }

        /* §9.5.3: the payload's strings, for messages written after construction. */
        this.payload = payload
        this.opener = null
        this.results = []
        this.index = -1

        /*
         * The project being read, so a federated result can say where it came
         * from without every option repeating the obvious — see {@link render}.
         */
        this.project = payload?.project?.slug ?? null

        /*
         * 🛑 §8.17.1's consent block, kept because a search is measured too.
         *
         * `search_queries` carries the same daily visitor hash a page view
         * does, so `required` has to govern it — and the server cannot see
         * `window`, so the assertion travels on the request. See
         * {@link consentParameter} and `App\Analytics\ConsentEvidence`.
         */
        this.analytics = payload?.analytics ?? null

        /* §8.16.10's search-as-you-type bookkeeping — see {@link query}. */
        this.timer = null
        this.inflight = null
        this.pending = null

        this.input = el('input', {
            type: 'search',
            role: 'combobox',
            'aria-expanded': 'false',
            'aria-controls': 'docup-results',
            'aria-autocomplete': 'list',
            'aria-label': t(payload, 'search_label'),
            'data-docup-search': '',
        })

        this.list = el('ul', { id: 'docup-results', role: 'listbox', class: 'results' })

        /*
         * 🛑 `role="status"` AND `aria-live="polite"`. The role is what older
         * screen readers act on and the attribute is what current ones do;
         * either alone leaves a reader population unannounced, and §8.15.8's
         * requirement is that the count is announced rather than that it is
         * marked up.
         */
        this.status = el('p', { class: 'status', role: 'status', 'aria-live': 'polite', 'aria-atomic': 'true' })

        this.modal = el('div', {
            class: 'modal',
            popover: 'auto',
            id: 'docup-search',
            role: 'dialog',
            'aria-modal': 'true',
            'aria-label': t(payload, 'search'),
        })

        /*
         * 🛑 Does this browser have the top layer? §18.4 allows "browsers
         * released within roughly two years", which is where `popover` lands —
         * so the attribute is set unconditionally and the fallback exists for
         * the tail. Detected rather than assumed, because the fallback has to
         * hide the element itself: a browser that ignores `popover` renders the
         * modal inline and open, which would put a search box in the middle of
         * every page.
         */
        this.usesPopover = typeof this.modal.showPopover === 'function'

        if (!this.usesPopover) {
            this.modal.setAttribute('hidden', '')
        }

        this.modal.append(this.input, this.list, this.status)

        this.input.addEventListener('input', () => this.schedule())
        this.input.addEventListener('keydown', (event) => this.onKey(event))

        /*
         * 🛑 The native `toggle` event, so a close by ANY route returns focus —
         * Escape, a click outside, `hidePopover()`, or the browser closing the
         * top layer for its own reasons. Handling only the Escape key would
         * leave a keyboard reader's focus on a removed element in three of those
         * four cases.
         */
        this.modal.addEventListener('toggle', (event) => {
            if (event.newState === 'closed') {
                this.restoreFocus()
            }
        })
    }

    get node() {
        return this.modal
    }

    /**
     * @param {HTMLElement} opener  what the focus goes back to
     * @param {string} typed  what the reader had begun to type there
     */
    show(opener, typed = '') {
        this.opener = opener ?? null

        if (this.usesPopover) {
            this.modal.showPopover()
        } else {
            // No top layer available. The modal still opens and still behaves;
            // what is lost is the overlay guarantee, not the feature.
            this.modal.removeAttribute('hidden')
        }

        this.input.focus()

        if (this.input.value.trim() === '') {
            // RM-699: an empty search box asks for a term rather than announcing none found.
            this.status.textContent = t(this.payload, 'search_prompt')
        } else {
            this.announce()
        }

        if (typed !== '') {
            this.input.value = typed
            this.schedule()
        }
    }

    hide() {
        if (this.usesPopover) {
            /*
             * `hidePopover()` throws on an already-closed popover, and a double
             * Escape is an ordinary thing a reader does.
             */
            if (this.modal.matches(':popover-open')) {
                this.modal.hidePopover()
            }

            // The `toggle` listener returns focus — see the constructor.
            return
        }

        this.modal.setAttribute('hidden', '')
        this.restoreFocus()
    }

    /** Whether the modal is currently showing, however it is being shown. */
    get isOpen() {
        return this.usesPopover
            ? this.modal.matches(':popover-open')
            : !this.modal.hasAttribute('hidden')
    }

    /** 🛑 §8.15.8: "Escape closes, focus returns, no trap." */
    restoreFocus() {
        if (this.leaving) {
            return
        }

        if (this.opener && typeof this.opener.focus === 'function') {
            this.opener.focus()
        }
    }

    onKey(event) {
        if (event.key === 'Escape') {
            event.preventDefault()
            this.hide()

            return
        }

        if (event.key === 'Tab') {
            /*
             * No trap, for the reason VersionSwitcher gives. 🛑 RM-700: and
             * the dialog closes, because it is aria-modal: left open, it held
             * the page beneath it hidden from assistive technology while the
             * focus moved there. The focus goes where Tab sends it, not back.
             */
            this.leaving = true
            this.hide()
            this.leaving = false

            return
        }

        const last = this.results.length - 1

        if (event.key === 'ArrowDown') {
            event.preventDefault()
            this.activate(this.index >= last ? 0 : this.index + 1)
        } else if (event.key === 'ArrowUp') {
            event.preventDefault()
            this.activate(this.index <= 0 ? last : this.index - 1)
        } else if (event.key === 'Enter' && this.index >= 0) {
            event.preventDefault()
            this.open(this.results[this.index], false)
        }
    }

    /** Go to a result, in this tab or in a new one. */
    open(result, newTab) {
        const href = safeAssetUrl(result?.href)

        if (href === null) {
            return
        }

        if (newTab) {
            window.open(href, '_blank', 'noopener')

            return
        }

        // A result on this very page loads nothing, so the dialog is closed
        // here, and the focus is not sent back to where the search began.
        this.opener = null
        this.hide()
        location.assign(href)
    }

    /**
     * 🛑 §8.15.6: a result opens with a mouse and by touch (RM-477).
     *
     * A listener and not a link inside the option: what is inside an
     * `option` is presentation to a screen reader, and a link there would be a
     * second stop for the Tab key. So the two ways a link opens in a new tab
     * are handled here as well.
     */
    clickable(option, result) {
        // The input keeps the focus, so the arrow keys go on working.
        option.addEventListener('mousedown', (event) => event.preventDefault())
        option.addEventListener('click', (event) => this.open(result, event.ctrlKey || event.metaKey || event.shiftKey))
        option.addEventListener('auxclick', (event) => {
            if (event.button === 1) {
                this.open(result, true)
            }
        })
    }

    /**
     * 🛑 §8.16.10's search-as-you-type: coalesce keystrokes into one query.
     *
     * Every keystroke restarts the timer, so a reader typing a word pays for
     * one request rather than one per letter — see {@link DEBOUNCE_MS} for why
     * the number is what it is. The empty case is handled **immediately**
     * rather than after the delay, because clearing the box is a reader asking
     * for the list to go away and making them wait 150 ms for that is the one
     * place the delay is visible.
     */
    schedule() {
        if (this.timer !== null) {
            clearTimeout(this.timer)
            this.timer = null
        }

        if (this.input.value.trim() === '') {
            this.abort()
            this.query()

            return
        }

        this.timer = setTimeout(() => {
            this.timer = null
            this.query()
        }, SearchModal.DEBOUNCE_MS)
    }

    /** Stop caring about whatever is in flight. */
    abort() {
        this.pending = null

        if (this.inflight) {
            this.inflight.abort()
            this.inflight = null
        }
    }

    /**
     * Run the query, or say plainly that search is not available.
     *
     * 🛑 **The response is applied only if it answers the current query.** The
     * endpoint echoes `query` back, and this is the reason it does: several
     * requests can be in flight at once and they do not come back in order, so
     * a response that did not say which query it answered could only be applied
     * by hoping. Without this check a reader who types `install` fast enough
     * can be left looking at the results for `inst` — which is not a visible
     * bug, just a search that feels unreliable.
     *
     * The `AbortController` is the optimisation and the echo check is the
     * correctness: an abort can lose the race with a response already in the
     * microtask queue, so the comparison has to happen whether or not the
     * abort worked.
     */
    async query() {
        const term = this.input.value.trim()

        if (!this.config.enabled || !this.config.endpoint) {
            this.render([])
            this.status.textContent = term === ''
                ? t(this.payload, 'search_prompt')
                : t(this.payload, 'search_not_configured')

            return
        }

        if (term === '') {
            this.render([])
            // RM-699: nothing typed is a prompt, not "0 results".
            this.status.textContent = t(this.payload, 'search_prompt')

            return
        }

        this.abort()

        /*
         * `AbortController` is absent in some older runtimes and in some test
         * environments; the echo check below is what makes the result correct,
         * so its absence costs a wasted response rather than a wrong one.
         */
        const controller = typeof AbortController === 'function' ? new AbortController() : null

        this.inflight = controller
        this.pending = term

        try {
            const response = await fetch(
                this.config.endpoint + '?q=' + encodeURIComponent(term) + this.consentParameter(),
                {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: controller?.signal,
                },
            )

            /*
             * RM-413: every place for a search was taken. Said as busy, not
             * as "0 results", which would be false, and not as unavailable,
             * because trying again in a moment will work.
             */
            if (response.status === 503) {
                if (this.pending === term) {
                    this.render([])
                    this.status.textContent = t(this.payload, 'search_busy')
                }

                return
            }

            /*
             * 🛑 RM-699: any other refusal is a failure, never "0 results".
             * A 429 from the penalty box, an ended session's 401 and a 500 all
             * rendered an empty list, and a reader concluded the documentation
             * had nothing on it. A 429 is said as busy, for the reason above.
             */
            if (!response.ok) {
                if (this.pending === term) {
                    this.render([])
                    this.status.textContent = t(
                        this.payload,
                        response.status === 429 ? 'search_busy' : 'search_unavailable',
                    )
                }

                return
            }

            const body = await response.json()

            /*
             * 🛑 Two checks, and they are not the same one twice. `pending`
             * catches a response to a query the reader has already moved past;
             * `body.query` catches a response that arrived out of order and
             * answers something else entirely. A server that echoed nothing
             * fails the second check closed, which loses a result rather than
             * showing the wrong one.
             */
            if (this.pending !== term || (body && body.query !== undefined && body.query !== term)) {
                return
            }

            this.render(body?.results ?? [])
        } catch (error) {
            /*
             * An abort is not a failure — it is this code having decided the
             * answer no longer matters — so it must not become "Search is
             * unavailable", which would flash an error at a reader who did
             * nothing but keep typing.
             */
            if (error?.name === 'AbortError') {
                return
            }

            /*
             * A failed query is reported as a failed query. Rendering an empty
             * list would tell the reader there are no results, which is a
             * different and false statement.
             */
            this.render([])
            this.status.textContent = t(this.payload, 'search_unavailable')

            return
        } finally {
            if (this.inflight === controller) {
                this.inflight = null
            }
        }

        this.announce()
    }

    /**
     * §8.17.1's consent assertion, as a query-string fragment or nothing.
     *
     * 🛑 A search is a request the reader made to get an answer, so unlike the
     * beacon it goes out whether or not consent was given — its arrival says
     * nothing, and the assertion has to be explicit. The server counterpart is
     * `App\Analytics\AnalyticsGate` asked with `ConsentEvidence::Parameter`;
     * the one rule both halves express is in `App\Analytics\ConsentEvidence`.
     *
     * 🛑 **Nothing is sent when consent is absent, rather than `consent=0`.**
     * Absence and a denial mean the same thing to the server — no row — and the
     * name is spelled in exactly one place in this file, so a value that
     * stood for "withheld" would be a second thing for the two sides to
     * disagree about for no gain. It also keeps the request byte-identical to
     * the one an older runtime sends, which is what makes this additive
     * (§8.1.11): a reader whose cache holds last week's chrome still searches,
     * and simply is not counted.
     *
     * `analytics.enabled` is checked as well as consent because it already
     * combines both of §8.17.1's switches (`App\Addons\AddonsPayload`): an
     * installation or project that measures nothing has no reason to carry an
     * assertion about measurement, and the server would refuse it first anyway.
     */
    consentParameter() {
        if (!this.analytics?.enabled || !hasAnalyticsConsent(this.analytics)) {
            return ''
        }

        return '&consent=1'
    }

    render(results) {
        this.results = Array.isArray(results) ? results : []
        this.index = -1
        this.list.replaceChildren()

        for (const [position, result] of this.results.entries()) {
            const option = el('li', {
                role: 'option',
                id: 'docup-result-' + position,
                class: 'option',
                'aria-selected': 'false',
            })

            const title = el('span', { class: 'title' })

            title.append(...segments(result.title_highlight, result.title ?? result.href ?? ''))
            option.appendChild(title)

            /*
             * 🛑 Where the result lives, and it is not decoration: §8.16.10's
             * cross-project search returns results from sibling projects, so
             * without this a reader has two identically titled options and no
             * way to tell which project either belongs to. Omitted for the
             * project being read, because repeating it on every option is noise
             * in the common case.
             */
            const where = [
                result.project && result.project !== this.project ? result.project : null,
                result.version || null,
            ].filter(Boolean).join(' · ')

            if (where !== '') {
                option.appendChild(el('span', { class: 'note' }, where))
            }

            const excerpt = el('span', { class: 'excerpt' })
            const marked = segments(result.highlight, result.excerpt ?? '')

            if (marked.length > 0) {
                excerpt.append(...marked)
                option.appendChild(excerpt)
            }

            this.clickable(option, result)
            this.list.appendChild(option)
        }

        this.input.setAttribute('aria-expanded', this.results.length > 0 ? 'true' : 'false')
        this.input.removeAttribute('aria-activedescendant')
    }

    activate(index) {
        this.index = index

        for (const [position, option] of Array.from(this.list.children).entries()) {
            const active = position === index

            option.setAttribute('aria-selected', active ? 'true' : 'false')
            option.classList.toggle('active', active)

            if (active) {
                // 🛑 The pattern's own rule: the input keeps focus and names the
                // active option. Moving focus into the list would stop the
                // reader typing, which is what "search-as-you-type" is.
                this.input.setAttribute('aria-activedescendant', option.id)
            }
        }
    }

    /** 🛑 §8.15.8's "announced result counts". */
    announce() {
        const count = this.results.length

        this.status.textContent = count === 1
            ? t(this.payload, 'search_one_result')
            : t(this.payload, 'search_results', { count })
    }
}

/**
 * 🛑 §8.7.17's cross-reference rewriter.
 *
 * > "The addons payload MUST carry the per-version cross-reference map so the
 * > client progressively rewrites visible hrefs for humans, with the 302
 * > remaining the no-JavaScript and AI-agent path."
 *
 * **Progressively**, which is the word that decides the design: the link already
 * works before this runs, because the server answers `/_/x/…` with a 302. So
 * this is an improvement to a working page and must never make one worse — a
 * component absent from the map is left exactly as it was, and nothing is
 * invented. §8.7.16's argument is that "sending every typo to the home page is
 * how a broken link becomes invisible", and a rewriter that guessed would do
 * precisely that on the client.
 *
 * 🛑 It rewrites `href` only. Not `src`, not a form action, not an element it
 * created: the requirement is about "visible hrefs for humans", and rewriting
 * anything that fetches would change what the page loads.
 */
function rewriteCrossReferences(map) {
    if (!map || Object.keys(map).length === 0) {
        return 0
    }

    let rewritten = 0

    for (const anchor of document.querySelectorAll('a[href]')) {
        const href = anchor.getAttribute('href')

        if (!href || !href.startsWith(XREF_PREFIX)) {
            continue
        }

        const rest = href.slice(XREF_PREFIX.length)
        const slash = rest.indexOf('/')
        const component = (slash === -1 ? rest : rest.slice(0, slash)).toLowerCase()
        const base = map[component]

        if (!base) {
            // Unknown component: left alone, so the server still 404s it.
            continue
        }

        anchor.setAttribute('href', base + (slash === -1 ? '' : rest.slice(slash + 1)))
        anchor.setAttribute('data-docup-xref', component)
        rewritten += 1
    }

    return rewritten
}

/**
 * §8.17.1's consent hook, read where consent actually lives.
 *
 * 🛑 **This is the enforcement point, and that is not a shortcut.** Consent is
 * a state held in the reader's browser by the operator's own consent-management
 * platform. The server cannot observe it, and a server that claimed to check it
 * would be checking something the client asserted — so DocUp defines the
 * contract and reads it here. `App\Analytics\AnalyticsGate` records the
 * consequence in full, including that a forged request bypasses this.
 *
 * `required` is the default and the signal must be strictly `true`. A page with
 * no consent platform therefore records nothing, which is the failure direction
 * that cannot create a liability for the operator.
 *
 * 🛑 The signal is resolved by **name on `window`**, never evaluated. The name
 * arrives from the operator's own configuration through the payload, and a
 * string from configuration passed to `eval` or `new Function` would be an
 * operator-supplied code path on every documentation page — which is what
 * §8.14's whole posture exists to prevent, and is a worse version of the
 * `DOCUP_ALLOW_RAW_HTML_BRANDING` escape hatch §20.4 at least makes an operator
 * opt into.
 */
function hasAnalyticsConsent(analytics) {
    const consent = analytics?.consent

    if (consent?.mode === 'assumed') {
        /*
         * The operator asserts a lawful basis established elsewhere. DocUp
         * records the event and makes no claim that it was exempt — see
         * `config/analytics.php` for why this mode is called `assumed` and not
         * `exempt`.
         */
        return true
    }

    const signal = consent?.signal

    if (typeof signal !== 'string' || signal === '') {
        return false
    }

    /*
     * One property lookup, `=== true`. Not truthiness: a consent platform that
     * sets the global to the string `'pending'` has not consented, and `'no'`
     * is truthy.
     */
    return window[signal] === true
}

/**
 * §8.17's beacon. One endpoint, three events — see
 * `App\Analytics\AnalyticsContract` for why they share a route.
 *
 * `sendBeacon` rather than `fetch` for the view event, because a page view is
 * sent as the reader leaves and a `fetch` is cancelled by the navigation. The
 * body carries the event, the path and 🛑 nothing identifying: no screen
 * dimensions, no client hints, no timing, no cookie. §8.17's compliance posture
 * is the reason the payload is this thin, and it is thin here rather than
 * filtered at the server so that there is nothing to filter.
 *
 * 🛑 The payload carries no `build` id, and that absence is the point: §8.9.4 permits a project to be resolved from the request's host and
 * path and from nothing else, so a build id in the body could only ever be
 * either ignored or a trusted project-resolution input arriving from a reader.
 * The server resolves `path` through the one `Resolver`, exactly as it resolves
 * a document.
 */
function sendAnalytics(payload, body) {
    const analytics = payload?.analytics

    if (!analytics?.enabled || !analytics.endpoint) {
        return false
    }

    if (!hasAnalyticsConsent(analytics)) {
        return false
    }

    const serialised = JSON.stringify({ path: location.pathname, ...body })
    const blob = new Blob([serialised], { type: 'application/json' })

    if (typeof navigator.sendBeacon === 'function') {
        return navigator.sendBeacon(analytics.endpoint, blob)
    }

    /*
     * `keepalive` is the fallback, not the first choice: it is capped at 64 KiB
     * across all in-flight requests and competes with whatever else the page is
     * doing, where `sendBeacon` is queued by the browser outside the page's
     * budget. A browser with neither records nothing, and that is acceptable —
     * §8.17.6 discards non-browser clients anyway.
     */
    if (typeof fetch === 'function') {
        fetch(analytics.endpoint, { method: 'POST', body: blob, keepalive: true }).catch(() => {})

        return true
    }

    return false
}

/** §8.17.3's page view. */
function sendPageView(payload) {
    return sendAnalytics(payload, { event: 'view' })
}

/**
 * §8.17.7's "was this page helpful", sent on a click.
 *
 * The same transport as the page view, deliberately: one transport is one set
 * of failure modes, and the server's single endpoint decides the event from the
 * body (see `App\Analytics\AnalyticsContract` for why the events share a
 * route rather than getting one each).
 */
function sendFeedback(payload, helpful) {
    return sendAnalytics(payload, { event: 'feedback', helpful: helpful === true })
}

/**
 * 🛑 §8.17.7's reader-facing half: "was this page helpful".
 *
 * ## It renders only where the answer has somewhere to go
 *
 * `analytics.enabled` in the payload is the installation switch AND the project
 * switch (`App\Addons\AddonsPayload::analytics()`), so an absent widget means
 * measurement is off. Asking a reader a question and discarding the answer is
 * worse than not asking: it spends their attention on nothing, and it implies
 * somebody is listening when nobody is.
 *
 * 🛑 Consent is **not** checked here, and that is not an oversight.
 * Consent is browser state that can change after load — a reader who accepts in
 * the operator's consent dialog and then clicks "Yes" should be recorded — so
 * the widget renders and {@link sendAnalytics} decides at click time. Which is
 * also why the outcome line distinguishes recorded from not recorded instead of
 * thanking the reader either way: a thank-you for an answer that was dropped is
 * a small lie told on every page.
 *
 * ## One opinion per reader per page per day, bounded at the server
 *
 * The buttons disable after a click, which is courtesy and not control: page
 * script can re-enable them and a reader can reload. What actually bounds it is
 * the rollup key — one row per (day, project, path, visitor) — so forty clicks
 * are one opinion. See the migration's note on `page_feedback`.
 */
function renderFeedback(host, payload) {
    const root = roots.get(host)

    if (!root) {
        return
    }

    const scheme = resolveScheme(payload)

    host.setAttribute('data-docup-scheme', scheme)
    applyDirection(host)

    const style = document.createElement('style')

    style.textContent = CSS + '\n' + hostTokens(payload?.branding?.theme?.tokens, scheme)

    const panel = el('div', { class: 'feedback' })
    const question = el('span', { class: 'question' }, t(payload, 'feedback_question'))

    /*
     * 🛑 `role="status"`, not a bare span. The outcome replaces a control
     * the reader just operated, and a screen-reader user who clicks "Yes" and
     * hears nothing has no way to know the click registered at all.
     */
    const outcome = el('span', { class: 'outcome', role: 'status' })

    const yes = el('button', { type: 'button' }, t(payload, 'feedback_yes'))
    const no = el('button', { type: 'button' }, t(payload, 'feedback_no'))

    const answer = (helpful) => {
        /*
         * 🛑 Consent is asked about separately, BEFORE sending, because
         * `sendAnalytics` returns false for three unrelated reasons -
         * analytics off, consent withheld, and the browser refusing the
         * beacon - and the reader was told the consent story for all three.
         * Somebody whose browser declined a beacon was informed their site
         * had no consent to measure, which is a false statement about the
         * operator's configuration shown to a reader.
         */
        if (!hasAnalyticsConsent(payload?.analytics)) {
            outcome.textContent = t(payload, 'feedback_not_recorded')

            return
        }

        if (sendFeedback(payload, helpful)) {
            /*
             * Disabled only once the answer is away. See this function's
             * docblock: consent is browser state that can change after load,
             * so a reader who clicks, is told consent is missing, accepts the
             * operator's dialog and clicks again must be able to - and the
             * first version disabled both buttons on that first refused
             * click, which made the behaviour the docblock describes
             * impossible.
             */
            yes.disabled = true
            no.disabled = true

            outcome.textContent = t(payload, 'feedback_thanks')

            return
        }

        /*
         * Queued, not recorded, is the most this can honestly claim either
         * way: `sendBeacon` reports that the browser accepted the payload for
         * transfer and never that the server stored it. So the failure branch
         * says what the reader can act on - try again - rather than naming a
         * cause this side cannot see.
         */
        outcome.textContent = t(payload, 'feedback_not_sent')
    }

    yes.addEventListener('click', () => answer(true))
    no.addEventListener('click', () => answer(false))

    panel.append(question, yes, no, outcome)
    root.append(style, panel)
}


/**
 * 🛑 §8.15.12's takeover of the generator's own search control.
 *
 * > "Where a generator ships its own search affordance, the addons runtime
 * > SHOULD take it over via a configurable per-project selector defaulting to
 * > `input[type='search'], [role='search'] input`, and MUST leave the
 * > generator's own search working untouched when `chrome_mode` is `off` or
 * > takeover is disabled."
 *
 * The `MUST` is the half with teeth, and it is why this function returns early
 * on one boolean the server computed: `search.takeover` is already false when
 * `chrome_mode` is `off`, so the runtime cannot implement half the rule by
 * checking one condition and forgetting the other.
 *
 * 🛑 Taking over means **intercepting the click and the typing**, never the
 * focus. It opened on focus once, and closing the search gives the focus back,
 * so it opened again: neither Escape nor Tab led away from it (RM-476). A person
 * who only passes the box on the way through the page is not searching.
 *
 * Nor is the control removed or disabled. If chrome's modal fails to open — an old browser, a
 * thrown error — the reader is left with a working generator search box rather
 * than a dead one. Removing it would be the version of this feature that breaks
 * search for the readers it was meant to help.
 */
function takeOverSearch(config, onOpen) {
    if (!config?.takeover || !config.selector) {
        return 0
    }

    let found

    try {
        found = document.querySelectorAll(config.selector)
    } catch {
        /*
         * The selector is per-project configuration and reaches here as a
         * string. An invalid one is a configuration mistake, not a reason to
         * stop rendering chrome — and it leaves the generator's own search
         * working, which is the §8.15.12 MUST.
         */
        return 0
    }

    let taken = 0

    for (const control of found) {
        // Chrome's own input matches the default selector. It must not take
        // itself over.
        if (control.hasAttribute('data-docup-search')) {
            continue
        }

        control.addEventListener('keydown', (event) => {
            const typed = event.key.length === 1 ? event.key : ''

            // Tab, the arrows and the browser's own shortcuts are left alone,
            // and so is an input method, whose first key names no character.
            if (event.ctrlKey || event.metaKey || event.altKey || event.isComposing || (typed === '' && event.key !== 'Enter')) {
                return
            }

            event.preventDefault()
            onOpen(control, typed.trim())
        })

        control.addEventListener('click', (event) => {
            event.preventDefault()
            onOpen(control)
        })

        control.setAttribute('data-docup-takeover', '')
        taken += 1
    }

    return taken
}

/**
 * The custom element. Everything a reader sees is inside its closed root.
 *
 * 🛑 `<docup-chrome>` renders at the **start of `<body>`** and is not inserted
 * into the documentation's own layout. §4.3/6 and §8.9.8 forbid rewriting
 * documentation, and moving a generator's nodes to fit chrome around them would
 * be exactly that, done by JavaScript instead of at ingest. The document is
 * untouched; chrome sits above it.
 */
class DocUpChrome extends HTMLElement {
    connectedCallback() {
        if (roots.has(this)) {
            return
        }

        // 🛑 Closed. See the module docblock: this is the whole of §8.15.5.
        const root = this.attachShadow({ mode: 'closed' })

        /*
         * 🛑 And then VERIFIED closed, which is not paranoia about our own
         * argument — it closes a real hole.
         *
         * Documentation JavaScript runs before this script does: an inline
         * script executes during parsing and this file is `defer`. So a page
         * can replace `Element.prototype.attachShadow` with a wrapper that
         * forces `{ mode: 'open' }`, and every guarantee in §8.15.5 would be
         * gone — `host.shadowRoot` would hand the page the version switcher to
         * read, restyle and hide, and nothing would look wrong.
         *
         * There is no way to recover a pristine `attachShadow` once the realm
         * has been patched; same-origin script owns the realm, and §14's threat
         * model already says documentation is "attacker-controlled HTML and
         * JavaScript on your own domain". What IS available is to notice. A
         * closed root makes `this.shadowRoot` null by definition, so a non-null
         * value here means the root we were handed is open — and chrome then
         * renders **nothing**.
         *
         * That turns a silent compromise into a visible absence, which is the
         * trade worth making every time: a reader who sees no version switcher
         * knows something is wrong, and a reader shown a switcher somebody else
         * controls does not.
         */
        if (this.shadowRoot !== null) {
            return
        }

        roots.set(this, root)
    }
}

/**
 * Render chrome into a host's closed root.
 *
 * 🛑 A function of this scope rather than a method on the element, and that is
 * a deliberate narrowing. `customElements.define` makes the class reachable
 * from any page script as `customElements.get('docup-chrome')`, so a `static
 * render` would have been a documented way for a documentation page to build
 * convincing fake chrome out of a payload it chose. It could draw a fake
 * switcher anyway — same origin, same DOM — but it should not be handed DocUp's
 * own renderer to do it with.
 */
function render(host, payload) {
    const root = roots.get(host)

    if (!root) {
        return
    }

    const scheme = resolveScheme(payload)

    host.setAttribute('data-docup-scheme', scheme)
    host.setAttribute('data-motion', payload?.branding?.theme?.tokens?.['motion.allow']?.light === '1' ? 'allow' : 'deny')
    applyDirection(host)

    const style = document.createElement('style')

    /*
     * 🛑 The token block comes AFTER the stylesheet, so a later declaration
     * of the same custom property wins without needing a specificity
     * argument. Both are `!important` and both match `:host`, so order is
     * the tie-break — and this is the order that makes the payload the
     * authority over the defaults.
     */
    style.textContent = CSS + '\n' + hostTokens(payload?.branding?.theme?.tokens, scheme)

    const banners = el('div', { class: 'banners' })

    for (const banner of payload?.notifications ?? []) {
        banners.appendChild(renderBanner(banner, payload))
    }

    const announcement = payload?.branding?.chrome?.announcement

    if (announcement?.markup) {
        const node = el('div', { class: 'banner announcement', 'data-tone': announcement.tone ?? 'notice' })

        setAnnouncement(node, announcement.markup)
        banners.appendChild(node)
    }

    const bar = el('div', { class: 'bar' })
    const brandName = payload?.branding?.theme?.tokens?.['brand.name']?.light
    const brand = el('span', { class: 'brand' })
    const logo = renderLogo(payload?.branding?.assets, scheme)

    if (logo) {
        brand.append(logo, document.createTextNode(' '))
    }

    brand.append(document.createTextNode(String(brandName ?? payload?.project?.name ?? t(payload, 'documentation'))))
    bar.appendChild(brand)

    for (const link of payload?.branding?.chrome?.navigation ?? []) {
        bar.appendChild(el('a', { class: 'option', href: link.href }, String(link.label ?? '')))
    }

    bar.appendChild(el('span', { class: 'spacer' }))

    const switcher = new VersionSwitcher(payload)
    const search = new SearchModal(payload)
    const searchButton = el('button', { type: 'button', 'aria-haspopup': 'dialog' }, t(payload, 'search'))

    searchButton.addEventListener('click', () => search.show(searchButton))

    bar.append(searchButton)

    const collection = VersionSwitcher.collectionOf(payload)

    if (collection) {
        bar.appendChild(new VersionSwitcher(payload, collection).node)
    }

    bar.appendChild(switcher.node)

    for (const download of payload?.downloads ?? []) {
        bar.appendChild(el('a', { class: 'option', href: download.href }, String(download.format)))
    }

    /*
     * §9.5.1 (WCAG 2.4.1, RM-281): the way past the banners and the bar. First
     * in the bar's own root, and it leads to the last thing in that root, so
     * the next Tab is the page's own first stop.
     *
     * 🛑 Not to the documentation's main content, which would be further on.
     * Focus can only be sent to an element made focusable, and §4.3/6 forbids
     * adding an attribute to the generator's nodes.
     */
    const past = el('span', { class: 'sr', tabindex: '-1' }, t(payload, 'page_start'))
    const skip = el('button', { type: 'button', class: 'skip' }, t(payload, 'skip'))

    skip.addEventListener('click', () => past.focus())

    root.append(style, skip, banners, bar, search.node, past)

    /*
     * The takeover is wired after the modal exists, so a reader who clicks
     * the generator's box before chrome finished rendering gets the
     * generator's own search — which is the degradation §8.15.12 asks for.
     */
    takeOverSearch(payload?.search, (opener, typed) => search.show(opener, typed))
}

/** One notification banner (§8.15.6), as text and at most one link. */
function renderBanner(banner, payload) {
    const node = el('div', {
        class: 'banner',
        'data-tone': banner.tone ?? 'notice',
        'data-kind': banner.kind,
        role: banner.tone === 'warning' || banner.tone === 'danger' ? 'alert' : 'status',
    })

    node.appendChild(el('span', {}, bannerText(banner, payload)))

    if (banner.href) {
        node.append(document.createTextNode(' '), el('a', { href: banner.href }, bannerAction(banner, payload)))
    }

    return node
}

/**
 * 🛑 The chrome's own words (§9.5.3, RM-20 D1-06).
 *
 * §8.14.3 makes chrome content structured data, so the payload carries a key and
 * substitutions rather than a sentence (`App\Addons\Banner`), and it
 * also carries the sentences' templates in the DOCUMENTATION's language
 * (`App\Addons\ChromeStrings`, from `lang/<code>/reader.php`). This runtime is a
 * static file and cannot read `lang/`, which is why they travel in the payload.
 *
 * The table below is the English default: what a payload from before the
 * `strings` key renders, and what fills any key a payload lacks. Keep its keys in
 * step with `lang/en/reader.php`'s `chrome` block — `chrome-runtime.test.mjs`
 * compares the two.
 *
 * 🛑 Every result is inserted as text, never as markup. The templates are
 * DocUp's own, but a substitution such as a version slug is a project's.
 */
const STRINGS = {
    skip: 'Skip to the page',
    page_start: 'Start of the page',
    documentation: 'Documentation',
    search: 'Search',
    search_label: 'Search this documentation',
    search_prompt: 'Type to search.',
    search_not_configured: 'Search is not configured for this project.',
    search_unavailable: 'Search is unavailable.',
    search_busy: 'Search is busy. Try again in a moment.',
    search_one_result: '1 result',
    search_results: ':count results',
    version: 'version',
    feedback_question: 'Was this page helpful?',
    feedback_yes: 'Yes',
    feedback_no: 'No',
    feedback_thanks: 'Thank you.',
    feedback_not_recorded: 'Not recorded — this site has not been given consent to measure.',
    feedback_not_sent: 'Not sent — your browser declined to send it. Try again?',
    banner_old_version: 'You are reading version :version, which is not the current version.',
    banner_development_version: 'This is the development version (:version). It may describe unreleased behaviour.',
    banner_pull_request: 'This is a pull-request build. It is not published documentation.',
    banner_page_untranslated: 'This page is not available in :requested.',
    this_language: 'this language',
    action_old_version: 'Go to the current version',
    action_page_untranslated: 'Read it in another language',
    action_default: 'Go there',
    version_page_absent: 'page not in this version',
    collection: 'Projects',
    api_viewer_unavailable: 'The API reference viewer is not available. The document above describes every operation.',
    api_document_unavailable: 'The API document could not be loaded.',
    api_try_it_out: 'Try it out sends requests from your browser to :origins. Whether they succeed is up to that API\'s own CORS settings. Anything you type stays in this page.',
}

/**
 * One string, from the payload when it has it, with `:name` placeholders filled.
 *
 * A placeholder with no value is left as written rather than emptied, so a
 * missing substitution is visible instead of silently making a sentence wrong.
 */
function t(payload, key, values = {}) {
    const given = payload?.strings?.[key]
    const template = typeof given === 'string' ? given : (STRINGS[key] ?? '')

    return template.replace(/:([a-z_]+)/g, (match, name) =>
        Object.prototype.hasOwnProperty.call(values, name) && values[name] !== undefined && values[name] !== null
            ? String(values[name])
            : match,
    )
}

/** Which catalogue key renders a banner kind, and which renders its link. */
const BANNER_KEYS = {
    'addons.old_version': ['banner_old_version', 'action_old_version'],
    'addons.development_version': ['banner_development_version', null],
    'addons.pull_request': ['banner_pull_request', null],
    'addons.page_untranslated': ['banner_page_untranslated', 'action_page_untranslated'],
}

function bannerText(banner, payload) {
    const keys = BANNER_KEYS[banner.kind]

    if (!keys) {
        return ''
    }

    // A missing version renders as nothing, and a missing
    // language as "this language", rather than as a visible placeholder.
    const values = { version: '', ...(banner.values ?? {}) }

    if (values.requested === undefined || values.requested === null) {
        values.requested = t(payload, 'this_language')
    }

    return t(payload, keys[0], values)
}

function bannerAction(banner, payload) {
    const keys = BANNER_KEYS[banner.kind]

    return t(payload, keys?.[1] ?? 'action_default')
}

/**
 * The entry point.
 *
 * 🛑 §8.15.7's three modes decide whether anything happens at all:
 *
 * - `injected` — chrome renders. The default.
 * - `api_only` — nothing renders, because the project is shipping its own
 *   chrome from the same payload (§8.14.14). The runtime still fetched the
 *   payload, which is harmless and is also how a historical artifact that
 *   carries the tags behaves after a project switches mode: no rebuild, no
 *   chrome, exactly as §8.15.7 intends.
 * - `off` — nothing renders and 🛑 **nothing is touched**: no cross-reference
 *   rewrite, no search takeover, no beacon. §8.15.12 requires the generator's
 *   own search to be "untouched" in this mode, and §17's exit criterion is that
 *   "per-project opt-out removes chrome on the next request with no rebuild" —
 *   which this is, because the mode arrives in the payload rather than in the
 *   artifact.
 */
async function start() {
    if (!buildId()) {
        return
    }

    let payload

    try {
        payload = await fetchPayload()
    } catch {
        /*
         * The payload is unreachable. Chrome is absent and the documentation is
         * untouched, which is the correct degradation: §8.15.4's whole posture
         * is that a reader without chrome still has their page.
         */
        return
    }

    if (!payload || payload.chrome_mode === 'off') {
        return
    }

    /*
     * The rewriter and the beacon run in `api_only` too. The map and the opt-in
     * are request-scoped facts about the document (§8.15.2), not chrome — and a
     * project shipping its own header has the same broken cross-references as
     * one using DocUp's.
     */
    rewriteCrossReferences(payload.cross_references)
    applyCanonical(payload.canonical)
    sendPageView(payload)

    if (payload.chrome_mode !== 'injected') {
        return
    }

    const tag = defineElement()

    if (tag === null) {
        return
    }

    registerFonts(payload?.branding?.theme?.fonts)

    const host = document.createElement(tag)

    document.body.prepend(host)
    render(host, payload)

    /*
     * 🛑 §8.17.7's widget gets a SECOND host with its own closed root,
     * appended rather than prepended, and both halves of that matter.
     *
     * Appended, because "was this page helpful" belongs after the content and
     * the chrome bar belongs before it — and §4.3/6 forbids moving the
     * generator's own nodes to make room, so the only two positions available
     * are the start and the end of `<body>`.
     *
     * Its own root, because one root would mean one `<style>` and one subtree
     * for two things that sit at opposite ends of the page; the element class
     * is the same, and {@see DocUpChrome} verifies closedness per instance.
     *
     * The guard is the payload's switch rather than the chrome mode, which is
     * already checked above: see {@link renderFeedback} for why a widget with
     * nowhere to send an answer is not drawn at all.
     */
    if (payload.analytics?.enabled === true) {
        const feedbackHost = document.createElement(tag)

        document.body.append(feedbackHost)
        renderFeedback(feedbackHost, payload)
    }

    /*
     * §8.14.7's footer (RM-57 D1-05): a third host at the end of
     * `<body>`, for the reason the feedback widget has its own — the end of
     * the page is the only other position §4.3/6 leaves, and a footer drawn in
     * the top bar's root would sit at the top. Not drawn at all when the
     * theme has no footer, so a project without one gains no empty element.
     */
    if ((payload?.branding?.chrome?.footer ?? []).length > 0) {
        const footerHost = document.createElement(tag)

        document.body.append(footerHost)
        renderFooter(footerHost, payload)
    }
}

/**
 * 🛑 §8.14.2's uploaded fonts, registered with the DOCUMENT (RM-662).
 *
 * The chrome's tokens named `docup-font-<id>` and nothing defined it: the
 * theme stylesheet's `@font-face` is never loaded on a documentation page
 * (§8.15.1 lets the injected markup carry the build id and nothing else), and
 * a `@font-face` inside a shadow root does not register. A `FontFace` added
 * to `document.fonts` is one every shadow root on the page can use.
 *
 * Only DocUp's own forms are accepted: a family of the `docup-font-` shape,
 * so a payload cannot shadow a family the documentation itself uses, and a
 * same-origin path to `/_/theme/font/<64 hex>.woff2`, which §8.14.10's
 * `font-src 'self'` admits and nothing else could be. A browser with no
 * `FontFace` keeps the fallback in the stack, as a failed load would.
 */
function registerFonts(fonts) {
    if (!Array.isArray(fonts) || typeof window.FontFace !== 'function' || !document.fonts) {
        return
    }

    for (const font of fonts) {
        const family = typeof font?.family === 'string' ? font.family : ''
        const url = typeof font?.url === 'string' ? font.url : ''

        if (!/^docup-font-[0-9a-f]{1,32}$/.test(family) || !/^\/_\/theme\/font\/[0-9a-f]{64}\.woff2$/.test(url)) {
            continue
        }

        try {
            document.fonts.add(new window.FontFace(family, 'url("' + url + '") format("woff2")', { display: 'swap' }))
        } catch {
            // Refused by the browser: the stack's fallback stands.
        }
    }
}

/**
 * 🛑 §8.14.7's logo, as an `<img>` from the asset host (RM-57 D1-05).
 *
 * The uploaded, sanitised logo reaches the payload, and this is what draws
 * it. The URL is the payload's — `ThemeAssets::urlFor()`, the
 * content-addressed asset host §8.14.11 serves and §8.14.16's `img-src` admits
 * — and only an absolute `http(s)` URL or a root-relative path is used, so a
 * payload carrying `javascript:` or `data:` draws no image rather than an
 * unexpected one. `alt` is empty because the brand's name is the text beside
 * it: an alt repeating it would be announced twice.
 *
 * The dark-scheme logo, when the theme has one, is used in the dark scheme;
 * §8.14.7 makes it fall back to `asset.logo`.
 */
function renderLogo(assets, scheme) {
    const asset = (scheme === 'dark' ? assets?.['asset.logo.dark'] : null) ?? assets?.['asset.logo']
    const url = safeAssetUrl(asset?.url)

    if (url === null) {
        return null
    }

    const attributes = { class: 'logo', src: url, alt: '', decoding: 'async' }

    // §8.14.11's dimensions, so the bar does not shift when the image loads.
    if (Number.isInteger(asset.width) && asset.width > 0) {
        attributes.width = String(asset.width)
    }

    if (Number.isInteger(asset.height) && asset.height > 0) {
        attributes.height = String(asset.height)
    }

    return el('img', attributes)
}

/** An absolute http(s) URL or a root-relative path, or null. */
function safeAssetUrl(value) {
    if (typeof value !== 'string' || value === '') {
        return null
    }

    // 🛑 A browser reads `/\host` as `//host`, another origin (RM-799, B29-12).
    if (value.includes('\\')) {
        return null
    }

    if (value.startsWith('/') && !value.startsWith('//')) {
        return value
    }

    try {
        const parsed = new URL(value)

        return parsed.protocol === 'https:' || parsed.protocol === 'http:' ? parsed.href : null
    } catch {
        return null
    }
}

/**
 * §8.14.7's footer: column headings and links, as text (RM-57 D1-05).
 *
 * 🛑 Text and `href` only, like the navigation in the bar. The links were
 * validated on save (`ChromeContent::links()`), and an `href` that is not
 * `http(s)` or root-relative is dropped here as well, so a payload from an
 * older revision cannot put a `javascript:` link at the foot of every page.
 */
function renderFooter(host, payload) {
    const root = roots.get(host)

    if (!root) {
        return
    }

    const scheme = resolveScheme(payload)

    host.setAttribute('data-docup-scheme', scheme)
    applyDirection(host)

    const style = document.createElement('style')

    style.textContent = CSS + '\n' + hostTokens(payload?.branding?.theme?.tokens, scheme)

    const footer = el('footer', { class: 'footer' })

    for (const column of payload?.branding?.chrome?.footer ?? []) {
        const section = el('section', { class: 'column' })

        section.appendChild(el('h2', { class: 'heading' }, String(column?.label ?? '')))

        const list = el('ul')

        for (const link of column?.links ?? []) {
            const href = safeAssetUrl(link?.href)

            if (href === null) {
                continue
            }

            const item = el('li')

            item.appendChild(el('a', { href }, String(link?.label ?? '')))
            list.appendChild(item)
        }

        section.appendChild(list)
        footer.appendChild(section)
    }

    root.append(style, footer)
}

/**
 * 🛑 §8.11.9: `rel=canonical` in the DOM, as well as in the `Link` header
 * (RM-119 B-61).
 *
 * Crawlers that ignore `Link` headers would otherwise see one indexable copy
 * per serving alias. The URL is the payload's, which is
 * `CanonicalLocations`' answer, the same one the header carries, so the two
 * cannot name different hosts.
 *
 * Runs in `api_only` as well as `injected`, beside the cross-reference
 * rewrite, because it is a fact about the document rather than chrome. In
 * `off` the caller has already returned: §8.15.7's opt-out touches nothing.
 *
 * A canonical link the generator wrote is updated in place, not removed and
 * not duplicated. Two canonical links that disagree make search engines
 * ignore both, and §4.3/6 forbids moving the generator's nodes; changing an
 * attribute moves nothing, as the cross-reference rewrite already does.
 *
 * Only an absolute http(s) URL is applied. Anything else is ignored rather
 * than repaired, so a malformed payload leaves the page as the generator
 * wrote it.
 */
function applyCanonical(href) {
    if (typeof href !== 'string' || href === '' || !document.head) {
        return
    }

    let url

    try {
        url = new URL(href)
    } catch {
        return
    }

    if (url.protocol !== 'https:' && url.protocol !== 'http:') {
        return
    }

    const existing = [...document.head.querySelectorAll('link[rel]')].filter((link) =>
        link.getAttribute('rel').toLowerCase().split(/\s+/).includes('canonical'),
    )

    if (existing.length > 0) {
        for (const link of existing) {
            link.setAttribute('href', url.href)
        }

        return
    }

    const link = document.createElement('link')

    link.setAttribute('rel', 'canonical')
    link.setAttribute('href', url.href)
    document.head.appendChild(link)
}

/**
 * Define the custom element, and survive the name already being taken.
 *
 * 🛑 A documentation page can call `customElements.define('docup-chrome', …)`
 * before this script runs, and then `createElement` would build **their**
 * element: `roots` would hold nothing for it and chrome would be silently
 * absent. So a taken name falls back to a suffixed one.
 *
 * 🛑 **And the honest limit, stated rather than implied.** This defends against
 * squatting, not against documentation JavaScript in general. §14's threat model
 * is explicit that "built documentation is attacker-controlled HTML and
 * JavaScript on your own domain", and a script on the page can remove the host
 * element, or draw a convincing fake switcher of its own, and no shadow root
 * prevents either. What §8.15.5 buys is that documentation CSS and
 * documentation script cannot **read or restyle** the real chrome — which is
 * what stops a reader's authentication state and version list being altered
 * under them. Removing chrome is vandalism a reader can see; silently changing
 * it is not.
 */
function defineElement() {
    const existing = customElements.get(TAG)

    if (existing === DocUpChrome) {
        return TAG
    }

    if (existing === undefined) {
        customElements.define(TAG, DocUpChrome)

        return TAG
    }

    const fallback = TAG + '-' + Math.random().toString(36).slice(2, 10)

    try {
        customElements.define(fallback, DocUpChrome)
    } catch {
        return null
    }

    return fallback
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start, { once: true })
} else {
    start()
}
})()
