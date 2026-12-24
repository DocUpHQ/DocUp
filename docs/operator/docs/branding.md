<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# Branding and themes

Give an installation, an organisation or a project its own logo, colours and
fonts. A theme is applied when a page is served, not when it is built, so
changing it means saving it, not rebuilding the documentation. Two projects
that share one build can still look completely different.

This page covers how themes work, how to change one, what uploads and values
DocUp accepts, the contrast check, and what DocUp will not let a theme do.

## How themes work

A theme is a set of values for **design tokens**: named settings such as
`color.brand.primary` or `asset.logo`. DocUp has a fixed list of 45 tokens, and
each one has a type and rules for the values it accepts. DocUp refuses a token
name that is not on the list, rather than ignoring it, so a misspelt
`colour.brand.primary` is an error, not a setting that silently does nothing.
[The token table](#the-token-table) lists them all.

### Where a token can be set

You can set tokens at three levels, and each overrides the one above it:

1. **The installation**: your defaults, for every organisation. Sign-in pages
   show this level and no other.
2. **An organisation**: one organisation's own, for every project in it.
3. **A project**: one project's own.

| Level | Where you change it | Who can change it |
|---|---|---|
| Installation | **Installation** › **Theme** in the dashboard | An installation administrator |
| Organisation | **Organisation** › **Theme**, or the API's `/api/v3/organisation/theme-revisions` | An organisation administrator |
| Project | The project's **Theme** page, or `/api/v3/projects/{project}/theme-revisions` | A project administrator |

The installation level has no API, because no API token may act for the whole
installation.

!!! note "Not available yet: a theme per domain or per version"

    DocUp 1.0 has no way to give one domain mount its own theme, so one project
    cannot look like two different products at two hosts. Nor can a version set
    its own colour scheme or banner. The banners for an old version, the
    development version and a pull-request build still appear, as
    [Reader chrome](addons.md#the-banners) describes.

### Lock a token

Any level can **lock** a token, and no level below it can then set that token.
An organisation that has agreed a brand guideline can lock `color.brand.primary`
and `asset.logo`, and leave its projects the other 43.

A lock applies to readers at once, including in projects that had already set
the token: their value is ignored, not only refused on their next save. So you
can lock a token after the fact.

You can lock a whole group by its heading, such as `Surfaces` or `Typography`.
DocUp expands the group to the tokens it holds when you save. A later release
that adds a token to the group does not widen a lock you already reviewed.

Locks are set through the API, with the draft. For an organisation, using a
token that holds `organisation.update`:

```bash
curl -X POST https://docs-admin.example.com/api/v3/organisation/theme-revisions \
  -H "Authorization: Bearer $DOCUP_TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"tokens": {"color.brand.primary": "#0b5cd5"}, "locks": ["color.brand.primary", "asset.logo"]}'
```

Then publish the revision the answer names, with
`POST /api/v3/organisation/theme-revisions/{themeRevision}/publish`. A project
that then tries to set a locked token is refused with `path_locked`. The
**Theme** page keeps the live revision's locks when you change a colour there.

### Light and dark are one token

A colour token holds two values, one for each colour scheme. They are set
together and inherited together. You cannot override the light value and
inherit the dark one, because that gives a palette nobody designed and a dark
scheme nobody checked.

## Change a theme

The steps are the same at every level. Only where you start differs:

- **The installation:** in the sidebar, under **Installation**, select **Theme**.
- **An organisation:** in the sidebar, under **Organisation**, select **Theme**.
- **A project:** open the project, and select **Theme**.

Then:

1. Open the theme page for the level you are changing.
2. Under **Draft a revision**, enter **Tokens** as a JSON object of token names
   and values. A colour token takes one value, or a pair:

    ```json
    {
      "color.brand.primary": {"light": "#0b5cd5", "dark": "#7aa7ff"},
      "font.body": "system-ui"
    }
    ```

3. On a project's page, choose the version to preview on, under **Preview on
   version**. The installation and organisation pages have no version to choose.
4. Select **Save draft and preview**. The preview shows exactly what a reader
   would get, and the contrast of each pair.
5. When the preview is right, select **Publish this revision**. The dashboard
   shows **Revision 3 is live. Readers receive it on their next page load.**,
   with your revision's number.

The **Theme** page edits tokens only. A draft saved there keeps the live
revision's navigation, footer, announcement, 404 text, e-mail wording and
locks, so changing a colour does not remove them. To change those, write a
revision through the API.

Publishing an organisation's theme changes every project in it that has not set
the same token, and publishing the installation's changes every organisation and
every sign-in page.

A draft changes nothing a reader sees until it is published. A preview applies
your draft at its own level, with every other level as published, so it shows
what publishing would really do.

Publishing replaces the previous revision, but does not delete it, because a
reader might hold a cached stylesheet that names the old revision. The
**Revisions** list shows the newest 25 and the live one, and says how many there
are in all.

### Why a change needs no cache clearing

Each published theme is a stylesheet whose address is a hash of its contents,
cached for a year. Change a token and the hash changes, so the next page names a
new address, and the old one is never asked for again. Two projects whose themes
work out the same share one stylesheet, so 500 projects cost one copy per
distinct theme.

## Upload a logo, favicon, social card or font

1. On a **Theme** page, under **Assets**, choose the **Kind** of file, enter a
   **Label**, and choose the **File**. An asset uploaded on the installation's
   page can be used by every theme; one uploaded on an organisation's page, by
   that organisation and its projects; one uploaded on a project's page, by that
   project only.
2. Select **Upload**. The dashboard shows the value to use, which is the
   asset's id. The same id is listed beside the asset afterwards.
3. Use that id as the value of the matching asset token, such as `asset.logo`,
   in a theme revision. A font goes in `font.body` or `font.heading` as
   `asset:<id>`.

A logo can be up to 512 KB, a favicon 256 KB, a font 1 MB and a social card
2 MB. You can lower these in `config/branding.php`, but no upload can be larger
than 2 MB.

DocUp handles each kind of upload differently:

- **Images are redrawn, not inspected.** DocUp decodes the image to pixels and
  writes a new PNG. Everything that was not a pixel is gone: location data in
  EXIF, colour profiles, XMP, and anything hidden after the image data. So a
  180 KB JPEG logo might come back as a slightly larger PNG.
- **An SVG is cleaned and written again.** DocUp copies the elements and
  attributes it allows into a **new** document, and leaves out scripts, event
  handlers, `<style>`, `<foreignObject>`, animation, filters and outside
  references. The logo still draws, and the response says what was left out.
  DocUp refuses an SVG with a `DOCTYPE` or an entity declaration, because those
  act on the parser before anything else runs. A `url(#gradient)` reference is
  kept, because every SVG gradient uses one, and so is a gradient's
  `href="#other"`, which Inkscape writes as `xlink:href`. An attribute holding
  a backslash is left out, because CSS reads it as an escape.
- **One image can be both a logo and a favicon.** Upload it once for each,
  and DocUp keeps one copy of the file.
- **A favicon or a social card cannot be an SVG.** Some browsers fetch a
  favicon outside the page's security rules, and crawlers fetch and serve a
  social card in ways DocUp cannot see.
- **A font must be WOFF2**, and DocUp checks its signature. DocUp does not redraw
  fonts: there is no safe way to do it in PHP, and adding a font parser would
  add risk rather than remove it. The browser's font engine handles the file in
  its own sandbox, served from your own domain.

### The asset host

Uploaded files are served from their own host, set by `DOCUP_ASSET_HOST`, and
pages show them only through `<img src>`. Every response from that host carries:

- `Content-Security-Policy: default-src 'none'; sandbox`, so the file can fetch
  nothing and runs with scripting off.
- `X-Content-Type-Options: nosniff`, so the declared type is the type.
- `Cache-Control: public, max-age=31536000, immutable`, because the address is a
  hash of the file, so the file cannot change.
- No cookies, in either direction.

If `DOCUP_ASSET_HOST` is unset, files are served from the dashboard's host
instead. That works, but is weaker, and `docup:doctor` warns about it.

## What a value can say

DocUp does not scan a value for things that look dangerous. It parses the value
into what the token is, then writes the CSS from what it parsed. A value that
does not parse is refused, with a reason. A value that parses is written in one
standard form, so `#FFF` comes back as `#ffffff`, and `rgb(11, 92, 213)` as
`rgb(11 92 213)`.

No token that becomes CSS can hold a function call, such as `url(...)`,
`var(...)`, `calc(...)` or `expression(...)`. These are not blocked by a check
you could get round with a different spelling: the rules for a value cannot
express them at all. A text token, such as `banner.text`, is words on the page
and never CSS, so `Upgrade to libcurl (8.9)` is accepted there.

### Fonts

A font is a name from the installation's font catalogue, one of CSS's generic
families, or a WOFF2 file you uploaded. It is never an address.

DocUp never fetches a font from another site, for two reasons. A remote font is
a request every reader's browser makes to a third party on every page, which is
sharing your readers' data without their agreement. And a font file is handed
to the operating system's font engine, which makes it the riskiest thing CSS
fetches.

An uploaded WOFF2 file works everywhere DocUp draws: the dashboard, the
sign-in pages, and the reader chrome on documentation pages, which loads the
file from the documentation host itself.

To offer a font to the whole installation, add its name to `font_catalogue` in
`config/branding.php`. DocUp writes no `@font-face` rule for a catalogue name:
the name only selects a font the reader's page already has. So the font must
be installed on your readers' machines, as it often is on a managed fleet, or
be loaded by the documentation's own stylesheet. If neither is true, readers
get the next font in the list, with no warning. To ship a font file to every
reader, upload it instead.

## The contrast check

When you publish, DocUp works out the WCAG 2.2 contrast ratio of a fixed set of
foreground and background pairs, in **both** colour schemes:

- **Below 3:1**, publishing is **refused**. You can override that by selecting
  **Publish below 3:1 contrast.** and giving a reason, which DocUp records on
  the revision and in the audit log.
- **Below 4.5:1 for text**, the theme is published with a warning.
- **A focus ring and a control's outline** are judged at 3:1, WCAG's measure for
  things that are not text, so they are refused below it, never just warned
  about.

### 🛑 This check is a safety net, and still lets you ship a theme that fails AA

Please read this rather than trust the green tick:

- **It checks the reader chrome, not your content.** Your generator's own CSS
  styles your documentation, and DocUp never changes it. A theme that passes here
  can sit above a page that fails.
- **It checks the pairs in its list, and no others.** A combination the chrome
  does not draw is not checked.
- **It judges all text at the small-text threshold**, because a token has no
  font size. A heading that would pass at 3:1 under WCAG's large-text allowance
  still gets a warning.
- **It cannot see text in an image.** A logo with words in it is outside the
  check.
- **It measures each colour's sRGB value.** A wide-gamut `oklch()` colour is
  judged at its nearest sRGB value, which is never less readable than what the
  screen shows.
- **A translucent colour is judged where the chrome paints it.** A surface with
  transparency is measured over your page colour, and your page colour over
  the browser's white or black, so a faint tint is judged by what it looks
  like on your page.

An accessible theme is one somebody checked. This check stops the worst.

## Navigation, footer, announcement and 404 page

The chrome around your documentation can carry navigation links, footer links,
an announcement and homepage blocks. All of it is **structured data**, never
HTML: a link is a label and a target, and a block is one of a fixed set of
types, with typed fields.

A link target is a path on your site, such as `/guide/`, or an `http://` or
`https://` address. DocUp refuses any other scheme, an address that starts
`//`, and any target holding a backslash, because a browser reads `/\host` as
another site.

The announcement is the one exception, and a small one. It can use five inline
elements, `strong`, `em`, `code`, `a` and `br`, and one attribute, `href`. DocUp
parses it with a real HTML parser and writes it again from what it allows.

### The 404 page

A heading and a sentence, both plain text. DocUp shows your build's own
`404.html` where there is one, and the primary mount's otherwise. This text is
what the chrome shows when there is neither.

It has no list of links, deliberately. A 404 page is served at an address that
does not exist, so every link on it would need to work from an unknown place,
and the navigation and footer around it are already the way back.

Write it in your documentation's language: a reader who reaches it was looking
for your documentation.

### 🛑 There is no tenant JavaScript, at any scope, ever

Not behind a setting, not for a project, not for an organisation, and not in
the future.

The argument for it is always "we already run JavaScript in our build", and
that is the reason against. Your build's JavaScript stays on the documentation
domain, where DocUp already treats it as hostile. A script in the chrome would
share a page with the version menu and the reader's sign-in.

Raw HTML in the page head is not available either, for the installation or for
anything else. A theme revision that carries it is refused with
`tenant_script_refused`. Earlier versions accepted it at installation
scope behind `DOCUP_ALLOW_RAW_HTML_BRANDING`, but no page ever showed it, so the
setting has been removed. If your `.env` still sets it, delete the line: DocUp
now ignores it.

### Per-project custom CSS is not available

DocUp does not offer per-project CSS. It would need a CSS parser that stays
within fixed time and memory limits on malformed or deeply nested input, and
whose output never brings back something the filter removed. That has not been
shown, so DocUp ships the token system alone.

## Sign-in pages use installation branding only

A sign-in page, for the dashboard or for a reader, shows **your installation's**
branding and nothing of a tenant's: no project name, no organisation name and no
tenant logo, whichever domain the reader came from. Set it under
**Installation** › **Theme**. Until you publish one, sign-in pages show DocUp's
own theme.

A tenant controls their own domain and their own theme. If a sign-in page used
the tenant's theme, that tenant could put their logo and their wording on a
sign-in form served by **your** dashboard. The password would still go to the
right place, which is what makes it hard to notice.

## Email

Email branding is a set of slots, not templates. You supply the greeting, a
paragraph before the button, a paragraph after it, a sign-off and a footer note.
DocUp supplies the layout, the button and its own footer, which you cannot
remove, because an email with no way back to its sender is one that recipients
report as spam.

Slots are Markdown without HTML: emphasis, a link and a paragraph break. A
link in an email needs a whole address, `https://…` or `mailto:…`, because a
mail client has no site to resolve `/guide` against. The intro slot can link
`{action_url}`, the same address as the email's button: `[See it]({action_url})`.
DocUp logs a slot it had to leave out of an email, such as one naming a value
that email does not have.
Placeholders such as `{project}` are filled in from a fixed list for each slot,
with the values escaped. DocUp refuses a placeholder that a slot does not offer
when you save it, rather than sending it as literal text in a thousand emails.

No slot offers a placeholder for the recipient's name or address.

## Ship your own chrome

Set a project's `chrome_mode` to `api_only`, and DocUp adds nothing to its pages.
Your own front end reads a versioned payload instead, and draws whatever you
like. The payload holds the token values for both schemes, the asset addresses
with their sizes, the navigation and footer, the announcement, the default
colour scheme and the version banner.

Every token value in the payload is a string. A flag is `"1"` or `"0"`, so
compare it with `"1"`: in JavaScript the string `"0"` is true. The theme's
`hash` is the SHA-256 of its stylesheet, the same value as in the stylesheet's
address.

The repository has a complete example:

- `resources/themes/api-only-reference.json`: the payload.
- `resources/themes/reference-chrome.html`: that payload drawn as chrome, with
  every accessibility decision explained.

A test checks that both match what DocUp produces.

The payload's `contract` field is its version. New keys do not change the
version. Removed keys and changed rules do, and get a new version.

## Weakening options, in one place

These are the project and component options that trade away a default
protection. None of them is a setting in `.env`: those are in [Unsafe
modes](operations.md#unsafe-modes). Each is set where the thing it belongs to is
edited, through the API or the dashboard, and the dashboard does **not** gather
them on one screen or mark them as weakening anything. This table is the one
place they are listed together, so check it before you assume a project uses
the defaults.

| Option | What it gives up | Where it is set |
|---|---|---|
| Shell commands | A build command is run by a shell, rather than as a list of arguments. | Not settable in 1.0: off for every component |
| Collision precedence | A later component may overwrite an earlier one's files. | Not settable in 1.0: off for every component |
| Shadowing override | A component may hide a path another component owns. | Per component |
| `allow_network_only_access` | A reader on an allowed network needs no identity. | Per project |
| Contrast override | A theme below 3:1 may be published. | Per theme revision |
| Custom CSS | Per-project CSS, if an installation could enable it. | Not built |

## The token table

**Cascade level** is how deep a token can go. In DocUp 1.0 you can set a token at
the installation, an organisation or a project; the mount and version levels are
read but cannot be set yet.

<!-- BEGIN GENERATED: token-table -->

### Identity

| Token | Type | Grammar | Cascade level | Default (light / dark) |
|---|---|---|---|---|
| `brand.name` | text | plain text to the token's length; no angle brackets, control characters or bidi overrides (≤ 60 characters) | installation → mount | `DocUp` |
| `asset.logo` | asset | a `logo` asset id | installation → mount | _none until uploaded_ |
| `asset.logo.dark` | asset | a `logo` asset id | installation → mount | _none until uploaded_ |
| `asset.favicon` | asset | a `favicon` asset id | installation → mount | _none until uploaded_ |
| `asset.social.card` | asset | a `social_card` asset id | installation → mount | _none until uploaded_ |

- `brand.name` — The wordmark, used wherever no logo asset is set and as the logo’s alt text.
- `asset.logo` — The light-scheme logo. Rendered via `<img src>` from the asset host.
- `asset.logo.dark` — The dark-scheme logo. Falls back to `asset.logo` when unset.
- `asset.favicon` — The favicon, re-encoded to PNG at ingest.
- `asset.social.card` — The Open Graph and social card image.

### Surfaces

| Token | Type | Grammar | Cascade level | Default (light / dark) |
|---|---|---|---|---|
| `color.surface.page` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#ffffff` / `#0b0e14` |
| `color.surface.raised` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#f6f7f9` / `#141a23` |
| `color.surface.sunken` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#eceef2` / `#05080c` |
| `color.border.subtle` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#dfe3e8` / `#242c38` |
| `color.border.strong` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#767f8c` / `#6b7687` |
| `color.focus.ring` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#0b5cd5` / `#79b8ff` |

- `color.surface.page` — The page background, and the backdrop every text pair in the contrast matrix is judged against.
- `color.surface.raised` — Cards, the header and the flyout.
- `color.surface.sunken` — Wells and inset regions.
- `color.border.subtle` — Dividers that separate without being seen.
- `color.border.strong` — Control outlines. Judged as a non-text pair at WCAG 1.4.11’s 3:1.
- `color.focus.ring` — 🛑 The focus indicator. DocUp meets WCAG 2.2 AA, so a visible focus indicator is a requirement, not a preference.

### Text

| Token | Type | Grammar | Cascade level | Default (light / dark) |
|---|---|---|---|---|
| `color.text.primary` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#16191f` / `#e7eaf0` |
| `color.text.secondary` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#4b5563` / `#a9b2c1` |
| `color.text.inverse` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#ffffff` / `#0b0e14` |
| `color.text.link` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#0b5cd5` / `#79b8ff` |

- `color.text.primary` — Body copy.
- `color.text.secondary` — Metadata and captions. Still held to 4.5:1 — small text is where a muted palette fails readers.
- `color.text.inverse` — Text on an accent fill.
- `color.text.link` — Links in chrome.

### Brand and state

| Token | Type | Grammar | Cascade level | Default (light / dark) |
|---|---|---|---|---|
| `color.brand.primary` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#0b5cd5` / `#4d93ff` |
| `color.brand.on-primary` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#ffffff` / `#06111f` |
| `color.brand.accent` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#a21f6b` / `#f58ac2` |
| `color.state.success` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#0f6b35` / `#5bd98d` |
| `color.state.warning` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#8a4b00` / `#e8a33d` |
| `color.state.danger` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#b3261e` / `#ff8f85` |

- `color.brand.primary` — Primary fills and the active state.
- `color.brand.on-primary` — Text on `color.brand.primary`. Its own token because deriving it is how a button ends up unreadable.
- `color.brand.accent` — The secondary brand fill.
- `color.state.success` — A build that passed, a verified domain.
- `color.state.warning` — A degraded binding, a stale version notice.
- `color.state.danger` — A failed build, a refusal.

### Code

| Token | Type | Grammar | Cascade level | Default (light / dark) |
|---|---|---|---|---|
| `color.code.surface` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#f3f4f6` / `#10151d` |
| `color.code.text` | colour | `#rgb` / `#rrggbb` / `#rrggbbaa` / `rgb()` / `hsl()` / `oklch()`, bounded numerics | installation → mount | `#16191f` / `#e7eaf0` |

- `color.code.surface` — The background of chrome’s own code spans. A generator styles its own blocks.
- `color.code.text` — Monospace text on `color.code.surface`.

### Typography

| Token | Type | Grammar | Cascade level | Default (light / dark) |
|---|---|---|---|---|
| `font.body` | font_stack | comma-separated catalogue names, CSS generics or `asset:<id>`; no URL ever | installation → mount | `system-ui, sans-serif` |
| `font.heading` | font_stack | comma-separated catalogue names, CSS generics or `asset:<id>`; no URL ever | installation → mount | `system-ui, sans-serif` |
| `font.mono` | font_stack | comma-separated catalogue names, CSS generics or `asset:<id>`; no URL ever | installation → mount | `ui-monospace, monospace` |
| `font.size.root` | length | a number from 12 to 24 in `px` | installation → mount | `16px` |
| `font.weight.heading` | count | an integer in the token's range (100–900) | installation → mount | `650` |
| `font.line-height.body` | ratio | a plain decimal in the token's range, no unit (1–2.5) | installation → mount | `1.6` |

- `font.body` — Body text. 🛑 Catalogue names or `asset:<id>` only — DocUp never fetches a remote font.
- `font.heading` — Headings.
- `font.mono` — Code and identifiers.
- `font.size.root` — The root font size every `rem` is relative to.
- `font.weight.heading` — Heading weight, as a variable-font axis value.
- `font.line-height.body` — 🛑 Unitless, so it scales when a reader enlarges the text (WCAG 2.2 SC 1.4.12).

### Shape and space

| Token | Type | Grammar | Cascade level | Default (light / dark) |
|---|---|---|---|---|
| `radius.small` | length | a number from 0 to 24 in `px`; bare `0` | installation → mount | `4px` |
| `radius.medium` | length | a number from 0 to 48 in `px`; bare `0` | installation → mount | `8px` |
| `space.unit` | length | a number from 2 to 16 in `px` | installation → mount | `4px` |
| `border.width` | length | a number from 0 to 8 in `px`; bare `0` | installation → mount | `1px` |

- `radius.small` — Inputs, badges and tags.
- `radius.medium` — Cards, the flyout and modals.
- `space.unit` — The spacing step every chrome gap is a multiple of.
- `border.width` — Default border thickness.

### Layout and chrome

| Token | Type | Grammar | Cascade level | Default (light / dark) |
|---|---|---|---|---|
| `layout.content.width` | length | a number from 20 to 120 in `rem`, `em`, `ch` | installation → mount | `48rem` |
| `layout.sidebar.width` | length | a number from 10 to 32 in `rem`, `em` | installation → mount | `18rem` |
| `chrome.header.style` | option | `solid` / `bordered` / `transparent` | installation → mount | `bordered` |
| `chrome.header.sticky` | flag | `true` or `false` | installation → mount | `true` |
| `chrome.sidebar.position` | option | `start` / `end` / `none` | installation → mount | `start` |
| `chrome.footer.style` | option | `solid` / `bordered` / `minimal` | installation → mount | `bordered` |

- `layout.content.width` — The measure chrome’s own text columns are capped at.
- `layout.sidebar.width` — The navigation column’s width.
- `chrome.header.style` — How the header separates from the page.
- `chrome.header.sticky` — Whether the header stays on screen while the reader scrolls.
- `chrome.sidebar.position` — 🛑 `start` or `end`, not left or right, because the sides swap in a right-to-left language.
- `chrome.footer.style` — How the footer separates from the page.

### Scheme and behaviour

| Token | Type | Grammar | Cascade level | Default (light / dark) |
|---|---|---|---|---|
| `scheme.default` | option | `light` / `dark` / `system` | installation → version | `system` |
| `scheme.toggle` | flag | `true` or `false` | installation → mount | `true` |
| `motion.allow` | flag | `true` or `false` | installation → mount | `true` |
| `banner.text` | text | plain text to the token's length; no angle brackets, control characters or bidi overrides (≤ 160 characters) | installation → version | _unset_ |
| `banner.tone` | option | `notice` / `warning` / `danger` | installation → version | `notice` |

- `scheme.default` — 🛑 One of the two tokens a **version** can set. DocUp reconciles it with the reader’s `prefers-color-scheme` setting.
- `scheme.toggle` — Whether chrome offers the reader a scheme switch.
- `motion.allow` — False suppresses chrome animation for every reader. `prefers-reduced-motion` is honoured regardless.
- `banner.text` — 🛑 The other token a version can set. Plain text: the formatting an announcement allows does not apply here.
- `banner.tone` — Which state colour the banner takes.

### Security

| Token | Type | Grammar | Cascade level | Default (light / dark) |
|---|---|---|---|---|
| `security.frame-ancestors` | origin_list | `'self'`, `'none'` or `https://` origins; never a wildcard | installation → project | `'self'` |

- `security.frame-ancestors` — 🛑 Per project, an explicit allowlist, never a wildcard. **Enforced** as the `frame-ancestors` directive of the documentation Content-Security-Policy, on every file the project serves, HTML or not. A published change takes effect with no rebuild: on a reader's next request, a revalidation included, and in a shared cache when its copy of a public page expires.

**45 tokens.** A test holds the count, so adding one is a deliberate decision. Every token is a row in this table, a value the contrast check may have to judge, and a property a theme moved from elsewhere has to find a match for.

<!-- END GENERATED: token-table -->

## Next steps

- [Reader chrome](addons.md): the header, menus, search box and banners that
  a theme styles.
- [Accessibility statement](accessibility.md): how accessible DocUp's own
  chrome is.
- [Unsafe modes](operations.md#unsafe-modes): the installation-wide settings
  that remove a protection.
