<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# DocUp brand guidelines

How DocUp looks and sounds on its own channels: this repository, the
GitHub organisation, docup.co.uk, DocUp's own manual, talks and slides.
Read it before you make anything that carries the DocUp name or logo.

Three other files go into more detail, and this guide doesn't repeat them:
- [VOICE.md](VOICE.md): how DocUp writes;
- [resources/brand/README.md](resources/brand/README.md): the logo files, and which to use where;
- [TRADEMARKS.md](TRADEMARKS.md): who may use the name and the logo, and how.

🛑 **On a customer's documentation, DocUp's brand steps back.** Organisations
brand their own reader pages, so nothing here applies to them. DocUp's identity
is for the people who run DocUp and for the project's own channels.

---

## 1. Foundation

**What DocUp is:** a self-hosted documentation portal. Upload the site your CI
builds, or let DocUp build it, and every version is served on your own
domains: public, or behind your company's sign-in.

**Mission:** give every organisation a documentation portal it can run
itself, with private docs, single sign-on and custom domains included, open
to everyone and safe by default.

**Values:**
- **No open core, ever.** Every feature is in the one Apache-2.0 repository, with no licence keys and no paid tier.
- **Safe by default.** Access is denied unless granted, anything uncertain fails closed, and builds run in a sandbox.
- **Honest about limits.** DocUp says what it doesn't do as plainly as what it does, and claims no certification it hasn't earned.
- **You own it.** Your servers, your domains, your data, and no outside account.
- **Simple to run.** A self-hoster's first 15 minutes decide everything.

**Personality:** plain-spoken, candid, security-serious, principled,
independent.

---

## 2. Logo

The logo is an open book whose spine rises into an arrow, beside the
wordmark "DocUp", with "Doc" in ink and "Up" in DocUp blue. The wordmark is
drawn from even, round-capped strokes, not typed in a font.

**Versions** (all in [`resources/brand/`](resources/brand/)):

| Version | Use it for |
|---|---|
| The logo (symbol and wordmark) | The default, wherever there is room: page headers, the README, the first and last slide. |
| The wordmark alone | Where the symbol is already nearby. |
| The symbol alone | Where there is no room for the name: app icons, the corner of a slide. |
| The small symbol | 48 px and below: favicons and browser tabs. It has no page lines, because fine detail turns to noise at small sizes. |
| The avatar | Profile pictures: the symbol in white on DocUp blue, safe for a circular crop. |

Each has a dark-background file. Use it on any background darker than mid-grey.

**Clear space:** keep a margin around the logo at least as wide as the "o"
in the wordmark. Nothing else goes inside it, including text and the edge of
the page.

**Minimum size:**
- the logo: 120 px wide on screen, 30 mm in print; below that, use the symbol alone;
- the symbol: 48 px; below that, the small symbol, down to 16 px.

**Don't:**
- stretch, squash, rotate or skew it;
- recolour it, or swap "Doc" and "Up"'s colours;
- add shadows, glows, outlines, gradients or 3-D;
- put it on a photo or a busy background without a plain panel behind it;
- retype "DocUp" in a font in place of the wordmark;
- rearrange the symbol and the wordmark, or lock it up with another logo;
- use it for a modified DocUp ([TRADEMARKS.md](TRADEMARKS.md) explains why).

---

## 3. Colour

The brand colours are the product's own default colours, so the website, the
README and the dashboard match.

| Role | Name | Hex | RGB | Contrast (WCAG 2.2) |
|---|---|---|---|---|
| **Primary** | DocUp blue | `#0B5CD5` | 11 92 213 | 5.99:1 on white, either way round |
| Text | Ink | `#16191F` | 22 25 31 | 17.6:1 on white |
| Secondary text | Slate | `#4B5563` | 75 85 99 | 7.56:1 on white |
| Accent | Magenta | `#A21F6B` | 162 31 107 | 7.13:1 on white |
| Background | White | `#FFFFFF` | 255 255 255 | |
| Raised background | Cloud | `#F6F7F9` | 246 247 249 | blue on it 5.59:1 |
| Borders | Mist | `#DFE3E8` | 223 227 232 | decorative only |

**Dark backgrounds:**

| Role | Hex | Contrast on Ink `#16191F` |
|---|---|---|
| Text | `#E6E9EE` | 14.46:1 |
| DocUp blue (dark) | `#6EA8FF` | 7.3:1 |

**Rules:**
- **One blue, used with intent.** Blue is for the logo's "Up", links, the main button and one highlight per view. Never fill a whole section with it: used everywhere, it marks nothing.
- **Magenta, at most once per page:** a "new" marker, or one key figure. Never beside blue in the logo, and never blue text on magenta or the reverse.
- **Status colours are for status only:** success `#0F6B35`, warning `#8A4B00`, danger `#B3261E`. Always with an icon and a word, never colour alone.
- **Contrast:** WCAG 2.2 AA is the floor. Body text is Ink or Slate on White or Cloud.
- **Print:** DocUp is screen-first and has no print colours. Use the hex values above, and check a proof.

---

## 4. Type

- **The product uses system fonts, on purpose.** The dashboard loads no web font: no request to a third party, nothing extra to download, and nothing for the content security policy to allow.
- **docup.co.uk uses Instrument Sans** (SIL Open Font License), hosted on docup.co.uk itself and never loaded from a font service.
- **Code uses JetBrains Mono** (SIL Open Font License), self-hosted in the same way. Its `0` and `O`, and `1` and `l`, are easy to tell apart in commands people paste.
- **Fallback:** `system-ui, sans-serif` for text and `ui-monospace, monospace` for code.

| Level | Typeface | Weight | Size | Line height |
|---|---|---|---|---|
| Headline | Instrument Sans | 600 | 40–48 px | 1.1 |
| Subhead | Instrument Sans | 600 | 20–24 px | 1.3 |
| Body | Instrument Sans | 400 | 17–18 px | 1.6 |
| Caption | Instrument Sans | 400 | 14 px | 1.5 |
| Label | Instrument Sans | 500 | 13–14 px | 1.4 |
| Code | JetBrains Mono | 400 | 0.9 em of the text around it | 1.5 |

- **Lines of text:** at most 70 characters.
- **Letter spacing:** the typeface's default. Never track out body text.
- **Sentence case everywhere,** labels included. No all-caps ([VOICE.md](VOICE.md)).
- **Avoid:** display and script faces, condensed faces, anything that needs a font service, and more than two families on a page.

---

## 5. Images and icons

**Show the real thing working:**
- real screenshots of DocUp, at real sizes, in a plain 1 px Mist frame or a neutral window frame;
- terminal sessions showing real commands;
- simple diagrams of how a request flows and where the boundaries are, in Ink lines with one blue highlight.

**Don't use:**
- screenshots edited to show something the release doesn't do, the same rule as in the writing;
- tilted perspectives or floating devices;
- stock photos of people pointing at laptops;
- abstract "data" backgrounds, or AI-generated illustrations;
- padlocks and shields: say what the safeguard is instead;
- clouds: DocUp is not a hosted service;
- mascots;
- anything that resembles Read the Docs' marks.

**Icons:** line icons on a 24 px grid, 2 px stroke, round caps and joins, to
match the wordmark. [Lucide](https://lucide.dev) (ISC licence) fits. Icons
label things and never decorate, and each one comes with a text label.

---

## 6. Writing

[VOICE.md](VOICE.md) is the full guide. In short:

> DocUp sounds like the engineer you'd trust with your private docs:
> plain-spoken, careful, and on your side.

- **Plain words, short sentences,** one idea each.
- **The reason beside the rule.** Facts and numbers, not adjectives.
- **Only what ships.** A claim describes what this release does by default.
- **British English,** sentence case, no exclamation marks.
- **Never:** "seamless", "effortless", "revolutionary", "blazing-fast", "unlock", "enterprise-grade"; "secure", "certified" or "compliant" as bare claims; "Community edition", "Pro" or "Enterprise". There is one edition.

---

## 7. Messages

**Tagline:** *Your docs, your servers, nothing held back.*

Use it under the logo, at the top of the README and the website, and in
profiles. Write it exactly like that: sentence case, with commas and a
full stop. Don't use it on its own where nobody has seen the name yet.

**The one-line description:** *A self-hosted documentation portal.*

**What to say, and what proves it.** Each message must still be true for the
release you're writing about, and each proof can be checked in the README.

| Message | Proof |
|---|---|
| **Your servers, your domains, your data.** DocUp runs on your infrastructure, with no outside account. | One `docker compose up`; several custom domains per project, each with automatic TLS. |
| **Private docs behind your own sign-in.** Each project chooses who may read it. | OpenID Connect, SAML, LDAP or DocUp's own reader accounts, per project, with a simulator that shows what any reader would get. |
| **Nothing held back, ever.** Single sign-on, private docs, custom domains and the audit log are in the same Apache-2.0 release as everything else. | An architecture test fails the build if a licence check ever appears. |
| **Safe by default, and honest about its limits.** | Private pages are never in a shared cache, anything uncertain fails closed, and the README lists what DocUp deliberately doesn't do. |

**Talking about Read the Docs:** DocUp is "an alternative to Read the Docs",
and is independent of it. Compare facts side by side, and stop there: no
put-downs of other projects.

---

## 8. In use

**README:**
- the logo, with its dark version through `<picture>`, then the tagline;
- at most three badges, chosen from test coverage, code quality, code review, build status, licence and latest release.

**GitHub:**
- the avatar as the organisation picture;
- `docup-social-preview.png` as the repository's social preview;
- "About": *Self-hosted documentation portal. Your docs, your servers, nothing held back. Apache-2.0.*

**docup.co.uk:**
- white pages, Ink text, one blue main button ("Install it");
- real screenshots, plenty of white space;
- a dark mode using the dark values in section 3.

**DocUp's own manual:** the product's default theme, which already uses this
palette. It shows the defaults look finished.

**Dashboard and sign-in pages:** DocUp's logo and favicon until an
installation sets its own. Reader pages show the organisation's branding.

**Slides and talks:**
- white slides, one idea each, Ink text, one blue highlight;
- real screenshots and real commands;
- the logo on the first and last slide, and the small symbol in a corner at most, not on every slide.

**E-mail from the project:** plain text or simple HTML, no image headers,
signed with a person's name and "DocUp".

---

## 9. Checklist

Before anything with the DocUp name goes out:

- [ ] The logo is an unaltered file from `resources/brand/`, with its clear space, at or above its minimum size.
- [ ] The dark version is used on dark backgrounds.
- [ ] Only the colours in section 3, and blue for one thing per view.
- [ ] Text meets WCAG 2.2 AA contrast.
- [ ] No more than two typefaces, and none loaded from a font service.
- [ ] Every claim is true of this release by default, and can be checked.
- [ ] No hype words, no exclamation marks, no bare "secure" or "certified".
- [ ] Screenshots are real and unedited.
- [ ] Nothing implies a second edition, or an affiliation with Read the Docs.

---

## Questions

The maintainer decides questions about the brand. Open an issue on
[GitHub](https://github.com/DocUpHQ/DocUp/issues). If you're asking in good
faith whether something is acceptable, the answer is usually yes, and thank
you for asking.
