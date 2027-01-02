<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# Reader chrome

**Reader chrome** is what DocUp adds around your documentation: the version
menu, a collection's menu, the search box, the notification banners and your branding. This page
covers how to change it, why it might be missing, and how Read the Docs'
styling maps onto it.

## How it works

When DocUp receives a build, it adds two tags just before the first `</head>`
of every HTML page: a deferred script, `/_/addons/docup.js`, and a
`<meta name="docup">` tag that names the build. Neither names your project or
version, so one build can be shared by several projects, and rebranded without
being rebuilt. Everything else arrives when the page loads, from
`GET /_/addons`, which DocUp works out from the page's own address and
authorises exactly as it did the page.

So **chrome changes without a rebuild.** A new logo, a different palette, a
banner switched off, or chrome removed altogether takes effect on the next page
load, with no change to your built files.

## Change a project's reader chrome

1. Open the project in the dashboard, and select **Reader chrome**.
2. Under **Chrome**, choose what readers get, as [Chrome modes](#chrome-modes)
   describes.
3. Under **Banners**, choose which banners readers see.
4. Under **Search**, choose whether DocUp's search replaces your generator's
   search box, and give a **Search box selector** if the default does not find
   it.
5. Under **Version order**, choose how versions are ordered. The same order
   decides the version menu and which version is `stable`.
6. Select **Save**. Readers see the change on their next page load.

## Chrome modes

| Mode | What a reader gets | When to use it |
|---|---|---|
| `injected` | DocUp's version menu, search and banners on every page. The default. | Almost always. |
| `api_only` | No chrome is drawn, but `/_/addons` still answers, so your own theme can draw a header from the same data. | You have a design system, and want chrome of your own. |
| `off` | No chrome, and nothing added: no cross-reference handling, no search takeover. | Your theme already does all of this, or you are investigating a problem. |

Switching to `off` removes chrome on the next page load. The two tags stay in
the built files, because DocUp never changes a stored build, but the script
reads the mode and does nothing.

### The `api_only` data

`GET /_/addons` returns a versioned document. `contract` is the version of the
document as a whole, and `branding_contract` the version of its theme data.
They change separately, because a new banner and a new theme token matter to
different code. A new key does not change a version. A removed key, or a value
whose rules change, does, and the old version keeps its meaning.

`resources/themes/api-only-reference.json` in the repository is a complete
example, generated from DocUp's real list of tokens, and a test checks that it
matches what DocUp sends.

## The banners

Three banners can each be switched off on the **Reader chrome** page:

| Banner | When it appears |
|---|---|
| You are reading an old version | The version is not the default, **and** comes before the default in the project's version order. |
| This is the development version | The version is the project's `latest`, follows a **branch**, and the project has a different `stable`. |
| This is a pull-request build | The page was requested on the installation's preview host. |

The first banner uses the project's version order, not a date. DocUp supports
five ways to order versions, and `v1.10` sorting before `v1.9` is the first bug
report every documentation host gets. A banner that judged "old" by date would
appear on a long-term support branch patched yesterday, and stay silent on a
two-year-old tag imported last week.

The second banner has three conditions for a reason: without the third, a
project with one version would say "this is the development version" on every
page, with nowhere to send the reader.

A fourth banner cannot be switched off. A page requested in a language the
project publishes, but that has not been translated yet, gets a 404 page **and**
a banner naming the languages it does exist in. DocUp never serves the English
page at a Japanese address.

## Collections

A collection presents several projects under one hostname, and is set up
through the API's `collections` endpoints. A project in a collection gets a
second menu in the bar, named after the collection. It lists the collection's parent project first, then
its members in the collection's order, and marks the one being read. Choosing
one opens that project's default version.

The menu lists only the projects **anyone may open**: a project, its mount and
its default version all public, and no access rule refusing a reader who has
not signed in. A member that any of these keeps from the public is left out
altogether, so its name never appears, even for readers who have signed in and
could open it. The list is the same for everyone because a menu that grew when
a reader signed in would tell them which private projects share the collection.

The menu appears only when there is somewhere else to go. A collection with no
other project a reader may open shows no collection menu at all.

When a project publishes more than one language, the version menu names each
version with its language, such as `v1 (en)` and `v1 (ja)`.

## Search

The search box in the chrome searches DocUp's own index, as [Search](search.md)
describes. When search cannot answer for a project, because nothing is indexed
yet or the index is behind the current access policy, the search box says so,
rather than offering a search that finds nothing.

When your generator has its own search box, DocUp's chrome takes it over: a click
in the box, Enter, or the first letter typed there opens DocUp's search. Moving
through the page with Tab does not. The box itself stays, so if DocUp's search
fails to open, your generator's search still works. With the takeover switched
off, the chrome mode set to `off`, or no search available for the project, DocUp
leaves your generator's search alone.

!!! note "If DocUp does not find your search box"

    The default selector is `input[type='search'], [role='search'] input`.
    Most themes match its second half. MkDocs Material, for instance, uses
    `<input type="text">` inside an element with `role="search"`. If your theme
    matches neither half, set **Search box selector** to something that matches
    its search box.

## If chrome is missing

There are four reasons, roughly in order of likelihood.

**1. DocUp could not add the tags to the build.** Some pages have no `<head>`,
are not valid UTF-8, or are bigger than the configured limit. DocUp **does not**
add bytes to a page it cannot read safely, because a wrongly declared character
set is a way to inject code, so it leaves such a page exactly as it was built.
If any page in a build is affected, the whole version falls back to `api_only`,
because chrome on some pages and not others is worse than no chrome.

To see whether this happened, ask the API about the version's latest build.
Open it from the project's **Builds** page: `BUILD` is the last part of that
page's address.

```bash
curl -s https://docs-admin.example.com/api/v3/builds/$BUILD -H "Authorization: Bearer $DOCUP_TOKEN" | jq .chrome
```

`mode_applied` is what readers of that build get, and `warning` names the
affected files. Its `advice` says what each kind of affected page means for
readers. A page that is not UTF-8 is the one to fix first: DocUp serves it as
UTF-8, so its text displays wrongly as well as lacking the chrome. The mode the project asked for is on its **Reader chrome**
page.

**2. A redirect page without a `<head>` is not a problem.** A page whose body is
only a redirect, as Antora writes at a site's root, is recorded but does not
cause a warning. A warning on every Antora build would teach you to ignore the
warning that matters.

**3. The project's chrome mode is `off` or `api_only`.** See [Chrome
modes](#chrome-modes).

**4. The build is older than a change to how DocUp adds the tags.** Each build
records the version of the code that added its tags. When an upgrade changes
that code, older builds keep the older result, because DocUp never changes a
stored build. Look for `stale: true` on a build, or a non-zero `stale_builds` on
the project, and re-apply the chrome as [Re-apply chrome to older
builds](#re-apply-chrome-to-older-builds) describes.

!!! warning "Every build from before this release reports as stale"

    The code that adds the tags is at version 4. Version 3 added them inside
    a `<title>` or a quoted attribute value that held the text `</head>`, such
    as `<meta name="description" content="How the </head> tag works">`. On
    such a page the chrome was missing and stray text showed at the top, or
    the browser tab showed the tags. If a page title or description of yours
    mentions `</head>`, re-apply the chrome.

    Version 2's tags were HTML
    and not XML, so a page ending in `.xhtml`, which browsers read as XML,
    showed an error instead of the page. If any of your sites has `.xhtml`
    pages, re-apply the chrome to them.

    Version 1 added them before the
    first `</head>` it found, even inside an HTML comment or a `<script>`
    string. On a page whose head contained `<script>var s = "</head>";</script>`,
    that broke the page, and a `</head>` inside a comment hid the chrome, while
    DocUp's record said the tags had been added.

    Version 2 skips comments, CDATA sections, `<script>` and `<style>` content,
    and refuses a page whose only `</head>` is inside one of them.

    DocUp cannot tell which older builds were affected, only which are older
    than the fix, without reading every stored page. Most were fine. Re-applying
    the chrome to all of them is the thorough answer. Re-applying it to none is
    fine if no page of yours writes `</head>` inside a comment or a script.

## Re-apply chrome to older builds

First, see what is out of date. This changes nothing:

```bash
docker compose exec app php artisan docup:reingest-chrome
```

Then re-apply the chrome, 100 versions at a time:

```bash
docker compose exec app php artisan docup:reingest-chrome --publish --limit=100
```

`--project` limits it to one project. The command works from the **stored
build**, so it needs no repository: that matters for uploaded versions, and for
repositories that have since moved. A rebuild would also pick up changes in the
repository that nobody asked for.

Some versions cannot move onto a re-applied build, and the command lists each
as `not done`, with the reason, and exits with status 1:

| Reason | Why | What to do |
|---|---|---|
| `pinned` | A rollback pinned the version, which stops every automatic publish. | Unpin it, or publish its build again yourself. |
| `not_selected` | A component did not select the re-applied build. Rare: the re-applied build takes the old one's commit, branch or tag and pin, so a promoted release moves onto it. | Rebuild the version. |
| `awaiting_approval` | The version publishes by hand. | Approve the new build. |
| `not_primary` | A component mounted beside the main one, such as an API reference under `/api/`, carries the old chrome. Only that component's own build can replace it. | Rebuild the version. |

Nothing is stored for a `pinned` or `not_primary` version, so running the
command again costs no space.

A promoted release, whose components are pinned to particular builds, moves
onto the re-applied build like any other version. The pin moves with it, and
the audit log records the move as `component.mount_pinned` with the reason
`chrome_reingested`.

On a version made of several components, each component's pages carry the
chrome from that component's own build. The project page warns when any of
them could not take it, and the chrome on each page follows the build that
serves it.

🛑 Each version gets a new build and is published again, so **every page in it
gets a new ETag**, and every reader's cache and every CDN entry for that project
is invalidated at once. On a large installation, do it in batches, at a time you
choose. Nothing does this for you during an upgrade, deliberately: an upgrade
is the worst time for it.

## Keyboard and accessibility

The chrome works with a keyboard throughout, and tests check its behaviour:

- **The first Tab stop** is a button that skips past the chrome, so a keyboard
  user does not go through it on every page. It shows only while it has focus.
- **The version menu** is a button and a list. Arrow keys move, Home and End
  jump to the ends, and both wrap. Esc closes it and returns focus to the button.
- **The search box** is an ARIA combobox. Arrow keys move through the results
  while the focus stays in the box, so you can keep typing, and a live region
  announces the number of results. Esc closes it and returns the focus.
- **Tab is never captured.** The chrome closes and lets the browser move on, so a
  keyboard user is never trapped in it.
- **`prefers-reduced-motion`** is honoured: there is no animation unless the
  reader has expressed no preference.
- **`prefers-color-scheme`** is reconciled with the project's `scheme.default`.
  A project set to `light` or `dark` gets what it asked for, and `system` follows
  the reader.
- **Right-to-left languages** are supported, from the page's own `dir`, or from
  its `lang` when there is none.

## The documentation's security policy

Every documentation response carries a `Content-Security-Policy` with three
directives:

```text
frame-ancestors <your project's token>; base-uri 'self'; object-src 'none'
```

`frame-ancestors` comes from the `security.frame-ancestors` theme token, which
defaults to `'self'`. It stops another site's page from framing your
documentation, and the reader's sign-in inside DocUp's chrome. It accepts a list
of sites, and refuses `*`.

The policy is **short on purpose.** A strict policy breaks Sphinx's inline
scripts, MathJax and Mermaid. An operator who meets that turns the policy off,
which is worse than a short policy nobody turns off.
`DOCUP_CSP_DOCUMENTATION_STRICT=true` adds `img-src`, `font-src` and
`connect-src`, which stop CSS from leaking data. That only matters with
per-project custom CSS, which DocUp does not offer, so most installations gain
nothing from it, and might lose a generator's inline font.

DocUp never sends CSP `sandbox` on documentation, at any setting. It would give
the page an opaque origin, which cannot read the cookie a private reader's
session needs, so it would sign out every reader of every private project.

### API reference pages

An API reference page is DocUp's own page, not a generator's, so it carries a
stricter policy of its own:

```text
default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline';
img-src 'self' data: <asset host>; font-src 'self' <asset host>;
connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self';
frame-ancestors <your project's token>
```

The page and its viewer load nothing from another site. `style-src` allows
inline styles because the chrome writes its own. A project administrator who
turns on "Try it out" for a reference adds that API's address to
`connect-src`, for that reference's page alone.

DocUp reserves two paths for API references:

- `/_/openapi/` on every documentation host serves the reference loader and
  the viewers DocUp ships. Each viewer file's name is its content's hash, so
  it is cached for a year.
- `openapi/` inside a version is where DocUp writes each reference. A build
  or an upload that writes there itself is refused, as
  `contract.openapi_reserved_path`.

`docup:doctor` reports the version of each viewer the release ships.

## Your documentation's CSS cannot restyle the chrome

The chrome draws inside a **closed** shadow root. Your documentation's
stylesheets cannot select anything inside it, reach it through `::part`, or hide
it with `!important` on the element that holds it. That is what lets a reader
trust that the version DocUp says they are reading is the one they are reading.

Two limits remain:

- **JavaScript on your page can remove the chrome.** Your documentation has full
  control of its own page, and no shadow root changes that. What the closed root
  prevents is a script **reading or changing** the real chrome, so your version
  list and your readers' sign-in cannot be altered under them. If a page forces
  the shadow root open, the chrome shows **nothing**, because no switcher is
  better than one someone else controls.
- **An overlay is made harder, not impossible.** The search window uses the
  browser's top layer, which nothing can draw over. The header uses the highest
  `z-index`, which a determined stylesheet can match.

## Moving from Read the Docs

Read the Docs' add-ons are styled with CSS custom properties, and most projects
that move have a block of them. In DocUp, the same choices are theme tokens, not
CSS you write: DocUp checks each value, checks the contrast, and builds the CSS
once. This table maps each Read the Docs property to its token. Where a row says
*no equivalent*, the notes say why.

<!-- BEGIN GENERATED: readthedocs-mapping -->

| Read the Docs property | Group | DocUp token | Notes |
|---|---|---|---|
| `--readthedocs-font-size` | Global | `font.size.root` | Both are the root font size every chrome measurement derives from. |
| `--readthedocs-flyout-background-color` | Flyout | `color.surface.page` | The version list is painted on the page surface. The bar that holds its button is `color.surface.raised`. |
| `--readthedocs-flyout-color` | Flyout | `color.text.primary` | Body text inside the flyout. |
| `--readthedocs-flyout-current-version-color` | Flyout | `color.brand.on-primary` | The current version is the selected option, painted on `color.brand.primary` — so the text colour is its pair. |
| `--readthedocs-flyout-font-family` | Flyout | `font.body` | Chrome uses one body family. |
| `--readthedocs-flyout-font-size` | Flyout | `font.size.root` | Derived, not independent — see the note below the table. |
| `--readthedocs-flyout-header-font-size` | Flyout | *no equivalent* | DocUp has no separate flyout header. Type size comes from `font.size.root` and a weight token alone, so a second size would be a new token with nothing to justify it. |
| `--readthedocs-flyout-item-link-color` | Flyout | `color.text.link` | Every link in chrome. |
| `--readthedocs-flyout-link-color` | Flyout | `color.text.link` | The same token: DocUp does not distinguish an item link from a section link. |
| `--readthedocs-flyout-section-heading-color` | Flyout | `color.text.secondary` | The flyout's notes and headings are secondary text. |
| `--readthedocs-notification-background-color` | Notifications | `color.surface.sunken` | DocUp's banners sit on the sunken surface, which is what distinguishes them from the header bar. |
| `--readthedocs-notification-color` | Notifications | `color.text.primary` | Banner text. |
| `--readthedocs-notification-font-family` | Notifications | `font.body` | One body family. |
| `--readthedocs-notification-font-size` | Notifications | `font.size.root` | Derived. |
| `--readthedocs-notification-link-color` | Notifications | `color.text.link` | The banner's one action link. |
| `--readthedocs-notification-title-background-color` | Notifications | `banner.tone` | 🛑 **Not a colour in DocUp.** The banner's emphasis is a **tone** — `notice`, `warning` or `danger` — which selects `color.state.*`. A tenant choosing an arbitrary colour could make a pull-request build look like a release, so DocUp fixes the tone for each kind of banner. |
| `--readthedocs-notification-title-color` | Notifications | `color.text.primary` | See the row above: the tone decides the accent, not the text. |
| `--readthedocs-notification-toast-font-size` | Notifications | *no equivalent* | DocUp renders no toast. Its banners are in the document flow at the top of the page, because a floating toast over third-party documentation covers content the reader came for. |
| `--readthedocs-search-font-family` | Search | `font.body` | One body family. |
| `--readthedocs-search-font-size` | Search | `font.size.root` | Derived. |
| `--readthedocs-search-color` | Search | `color.text.primary` | Text in the search modal. |
| `--readthedocs-search-content-background-color` | Search | `color.surface.page` | The modal is painted on the page surface so it reads as a sheet above the document. |
| `--readthedocs-search-content-border-color` | Search | `color.border.strong` | The modal's own border. |
| `--readthedocs-search-input-background-color` | Search | `color.surface.page` | The input shares the modal's surface. |
| `--readthedocs-search-result-section-color` | Search | `color.text.link` | A result's title, which is a link. |
| `--readthedocs-search-result-section-subheading-color` | Search | `color.text.secondary` | A result's breadcrumb. |
| `--readthedocs-search-result-section-highlight-color` | Search | *no equivalent* | A matched term has no colour of its own in DocUp: it is bold and underlined. A tint behind it would be a background the contrast check does not judge. |
| `--readthedocs-search-result-section-border-color` | Search | *no equivalent* | DocUp draws no border between results; space separates them. |
| `--readthedocs-search-backdrop-color` | Search | *no equivalent* | The backdrop is fixed, a 45% black, so it dims every theme the same way. |
| `--readthedocs-search-filters-border-color` | Search | *no equivalent* | DocUp's search filters are not a styled surface of their own in its chrome. |
| `--readthedocs-search-footer-background-color` | Search | *no equivalent* | DocUp's search modal has no footer: its keyboard hints are announced through the live region rather than printed in a bar. |
| `--readthedocs-search-footer-code-background-color` | Search | *no equivalent* | See the row above — no footer, so no key legend to style. |
| `--readthedocs-search-footer-code-border-color` | Search | *no equivalent* | See the row above. |

Read the Docs documents 33 addon CSS custom properties. 24 have a DocUp token; the rest have no equivalent, and the Notes column says why rather than inventing one.

<!-- END GENERATED: readthedocs-mapping -->

Three of those rows map a **font size** onto `font.size.root`. DocUp has one
base size and works out the chrome's sizes from it, so you cannot make the
version menu's text smaller without the banners' text. If that matters to you,
raise it before you move, not after.

One row maps a colour onto something that is not a colour:
`--readthedocs-notification-title-background-color` becomes `banner.tone`, which
chooses from a fixed set of state colours. A tenant who could choose any banner
colour could make a pull-request build look like a release.

## Next steps

- [Branding and themes](branding.md): set the tokens that style the chrome.
- [Search](search.md): what the chrome's search box searches.
- [Accessibility conformance report](accessibility-report.md): how the chrome
  measures against WCAG 2.2.
