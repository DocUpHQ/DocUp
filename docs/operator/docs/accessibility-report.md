# Accessibility conformance report

| | |
|---|---|
| Product | DocUp, before version 1.0 |
| Report date | 17 December 2026 |
| Contact | <accessibility@docup.co.uk> |
| Standard | Web Content Accessibility Guidelines (WCAG) 2.2, levels A and AA |

This report follows the structure of the Voluntary Product Accessibility Template
(VPAT®) 2.5. It is the maintainers' own assessment. The
[accessibility statement](accessibility.md) is the short version.

## Result

Of the 55 criteria, DocUp supports 38, partially supports 4, and 13 do not apply.
It does not yet conform to level A or level AA, because conformance needs every
criterion met.

## What was assessed

- **The dashboard**: the pages people sign in to, to manage documentation.
- **The reader's controls**: the bar DocUp adds to a documentation page, with its
  version menu and search, and the pages DocUp shows when a page is missing or
  needs a sign-in.

**Not assessed:** the documentation an organisation publishes, which is its own
content; a theme an organisation makes; the page-feedback control in a real
browser; DocUp's command line; and this guide.

## How it was assessed

- Automated tests in Google Chrome on every change: keyboard reach, visible
  focus, focus order, titles, contrast in light and dark, a 320-pixel screen, text
  spacing and target size.
- Signing in to a protected page with a keyboard alone, in Chromium, Firefox and
  WebKit.
- The axe checker on every dashboard page, and on the reader's controls closed
  and open.
- A read-through of each page's source against each criterion.

## Terms

- **Supports**: at least one way of using the feature meets the criterion, with no
  known defect.
- **Partially supports**: some of it does not meet the criterion.
- **Not applicable**: DocUp has nothing the criterion covers.

## Level A

| Criterion | Result | Remarks |
|---|---|---|
| 1.1.1 Non-text content | Supports | Logos have a text alternative, or an empty one where the name is beside them. The analytics chart is a picture of the table under it. The two-factor QR code has its key in text. |
| 1.2.1 Audio-only and video-only (prerecorded) | Not applicable | DocUp has no audio or video of its own. |
| 1.2.2 Captions (prerecorded) | Not applicable | No audio or video. |
| 1.2.3 Audio description or media alternative | Not applicable | No audio or video. |
| 1.3.1 Info and relationships | Supports | Headings, labels, table headers and groups are in the markup. |
| 1.3.2 Meaningful sequence | Supports | The reading order is the visual order. |
| 1.3.3 Sensory characteristics | Supports | No instruction relies on shape, size or position. |
| 1.4.1 Use of colour | Supports | Links are underlined. States are written as well as coloured. |
| 1.4.2 Audio control | Not applicable | No audio. |
| 2.1.1 Keyboard | Supports | Every control is reached and worked by keyboard, checked on 16 dashboard pages and the reader's controls. Setting up reader access, and signing in to a protected page, are each done from start to finish without a mouse. |
| 2.1.2 No keyboard trap | Supports | Tab always moves on. Escape closes the version menu and the search, and the focus goes back. |
| 2.1.4 Character key shortcuts | Not applicable | There are no single-key shortcuts. |
| 2.2.1 Timing adjustable | Supports | The dashboard signs a person out after 15 idle minutes. It warns two minutes before, and one key press keeps them in. A second limit, 12 hours after signing in, cannot be extended, because it is what ends a stolen session: the dashboard says so ten minutes before, with the time left, and signing in again starts a new session. |
| 2.2.2 Pause, stop, hide | Not applicable | Nothing moves, blinks or updates by itself. |
| 2.3.1 Three flashes or below threshold | Supports | Nothing flashes. |
| 2.4.1 Bypass blocks | Supports | Dashboard pages have a main landmark and headings, and the links between a project's pages come before the main landmark. On a documentation page, the first stop in DocUp's bar is a button that leads past it. |
| 2.4.2 Page titled | Supports | Every dashboard page has its own title. A documentation page's title is its author's. |
| 2.4.3 Focus order | Supports | The focus follows the reading order. A dialog takes the focus and gives it back. |
| 2.4.4 Link purpose (in context) | Supports | Links make sense by themselves or in their table row. |
| 2.5.1 Pointer gestures | Not applicable | Nothing needs a path or several fingers. |
| 2.5.2 Pointer cancellation | Supports | Controls act on release. |
| 2.5.3 Label in name | Supports | A control's accessible name contains its visible text. |
| 2.5.4 Motion actuation | Not applicable | Nothing responds to moving the device. |
| 3.1.1 Language of page | Supports | Dashboard pages declare their language. A documentation page's language is its author's. |
| 3.2.1 On focus | Partially supports | On the dashboard, the focus changes nothing. If a project lets DocUp take over the documentation's own search box, focusing that box opens DocUp's search. |
| 3.2.2 On input | Supports | Changing a field does not submit a form or move the person. |
| 3.2.6 Consistent help | Not applicable | DocUp's pages carry no help mechanism. |
| 3.3.1 Error identification | Supports | Each refused value is said beside its field, in words, and tied to it. |
| 3.3.2 Labels or instructions | Supports | Every field has a visible label. |
| 3.3.7 Redundant entry | Supports | Nothing is asked for twice, except a password asked for again for security. |
| 4.1.2 Name, role, value | Partially supports | Checked with axe on every dashboard page and on the reader's controls, closed and open. API reference pages drawn by Swagger UI 5.36.0 nest a link inside each operation's expand button, in Swagger UI's own markup. |

## Level AA

| Criterion | Result | Remarks |
|---|---|---|
| 1.2.4 Captions (live) | Not applicable | No live media. |
| 1.2.5 Audio description (prerecorded) | Not applicable | No video. |
| 1.3.4 Orientation | Supports | Works in both orientations. |
| 1.3.5 Identify input purpose | Supports | Name, e-mail, password and one-time-code fields say what they are for. |
| 1.4.3 Contrast (minimum) | Partially supports | DocUp's own pages and default theme meet 4.5:1 in light and dark, measured in a browser. An organisation can set its own colours: DocUp warns below 4.5:1, and refuses below 3:1 unless an administrator overrides it, so a theme that does not meet this criterion can be published. API reference pages drawn by ReDoc 3.3.0 or Swagger UI 5.36.0 have muted labels and secondary text below 4.5:1 in the viewer's own styles, measured with axe on the petstore reference. |
| 1.4.4 Resize text | Supports | Text enlarges to 200% without loss. |
| 1.4.5 Images of text | Supports | None, apart from logos. |
| 1.4.10 Reflow | Supports | No sideways scrolling at 320 pixels. Wide tables scroll by themselves. |
| 1.4.11 Non-text contrast | Supports | Field borders, focus rings and chart bars are 3:1 or more in DocUp's own colours. A custom theme below 3:1 is refused, unless an administrator overrides it. |
| 1.4.12 Text spacing | Supports | Nothing is cut off when spacing is increased. |
| 1.4.13 Content on hover or focus | Not applicable | Nothing extra appears on hover or focus. |
| 2.4.5 Multiple ways | Supports | Documentation can be reached by its own links and by search. Each of a project's dashboard pages links to the project page and to the others. |
| 2.4.6 Headings and labels | Supports | They describe what they head or label. |
| 2.4.7 Focus visible | Supports | Checked at every stop on every page in the sweep. |
| 2.4.11 Focus not obscured (minimum) | Supports | Nothing covers the focused control. |
| 2.5.7 Dragging movements | Not applicable | Nothing is dragged. Lists are reordered with buttons. |
| 2.5.8 Target size (minimum) | Partially supports | DocUp's own controls are 24 by 24 pixels or have the spacing the criterion allows. API reference pages drawn by Swagger UI 5.36.0 have smaller operation links, in Swagger UI's own styles. |
| 3.1.2 Language of parts | Supports | The dashboard is in English and French, its error messages included. The sentences that exist only in English (a refusal's technical explanation and the warnings about unsafe settings) are marked as English. |
| 3.2.3 Consistent navigation | Supports | Repeated links are in the same order. |
| 3.2.4 Consistent identification | Supports | The same thing has the same name throughout. |
| 3.3.3 Error suggestion | Supports | Messages say what is expected. |
| 3.3.4 Error prevention (legal, financial, data) | Supports | Deleting an identity binding, removing a reader rule and revoking a share link each ask first, and say that it cannot be undone. |
| 3.3.8 Accessible authentication (minimum) | Supports | Password managers and pasting work in every sign-in field. There is no puzzle to solve. |
| 4.1.3 Status messages | Supports | Results and errors are announced without moving the focus. |

## Known gaps

- **1.4.3 Contrast (minimum)**
- **2.5.8 Target size (minimum)**
- **3.2.1 On focus**
- **4.1.2 Name, role, value**

Two are an organisation's choice: its own theme colours (1.4.3), and letting DocUp take over its search box (3.2.1). The others are in the API reference viewers DocUp ships, ReDoc and Swagger UI, whose own styles and markup DocUp does not change: their muted text (1.4.3), Swagger UI's small operation links (2.5.8), and the link Swagger UI nests in each operation's button (4.1.2).

## EN 301 549

EN 301 549 is the European standard public bodies use when they buy software.
This maps DocUp to version 3.2.1 (2021-03), chapter by chapter.

| Chapter | Applies? | Result | Remarks |
|---|---|---|---|
| 4 Functional performance statements | Yes | Partially supports | See the table below. |
| 5 Generic requirements | Partly | Supports | DocUp runs in a browser, so there is no closed functionality (5.1), and it uses no biometrics (5.3). It has no accessibility setting that needs turning on (5.2). Exported documentation is the same files that were published (5.4). |
| 6 Two-way voice communication | No | Not applicable | |
| 7 Video capabilities | No | Not applicable | |
| 8 Hardware | No | Not applicable | |
| 9 Web | Yes | Partially supports | Each clause 9.x.y.z is WCAG 2.1 criterion x.y.z, at levels A and AA. See below. |
| 10 Non-web documents | No | Not applicable | DocUp supplies none. Files an organisation publishes are its own. |
| 11 Software | Partly | Not evaluated | DocUp's command-line tools were not assessed. |
| 12 Documentation and support | Yes | Not evaluated | The operator guide describes the keyboard behaviour of the reader's controls (12.1.1). The guide's own accessibility (12.1.2) and support (12.2) were not assessed. |
| 13 Relay and emergency services | No | Not applicable | |

### Chapter 9: where DocUp falls short

Every other clause in 9.1 to 9.4 is supported or does not apply. Clause 9.6, WCAG conformance, is not met while these remain.

| Clause | Remarks |
|---|---|
| 9.1.4.3 Contrast (minimum) | DocUp's own pages and default theme meet 4.5:1 in light and dark, measured in a browser. An organisation can set its own colours: DocUp warns below 4.5:1, and refuses below 3:1 unless an administrator overrides it, so a theme that does not meet this criterion can be published. API reference pages drawn by ReDoc 3.3.0 or Swagger UI 5.36.0 have muted labels and secondary text below 4.5:1 in the viewer's own styles. |
| 9.3.2.1 On focus | On the dashboard, the focus changes nothing. If a project lets DocUp take over the documentation's own search box, focusing that box opens DocUp's search. |

EN 301 549 also lists 9.4.1.1, Parsing. WCAG 2.2 removed that criterion and it was not assessed.

### Chapter 4: functional performance statements

| Statement | Result | Remarks |
|---|---|---|
| 4.2.1 Usage without vision | Partially supports | Names, roles and announcements are in place and checked by tools. |
| 4.2.2 Usage with limited vision | Partially supports | Contrast, zoom and reflow are met in DocUp's own colours. An organisation's theme can fall below 4.5:1. |
| 4.2.3 Usage without perception of colour | Supports | |
| 4.2.4 Usage without hearing | Supports | DocUp makes no sound. |
| 4.2.5 Usage with limited hearing | Supports | |
| 4.2.6 Usage with no or limited vocal capability | Supports | Nothing needs speech. |
| 4.2.7 Usage with limited manipulation or strength | Supports | Everything works with a keyboard and one key at a time. |
| 4.2.8 Usage with limited reach | Not applicable | |
| 4.2.9 Minimise photosensitive seizure triggers | Supports | Nothing flashes. |
| 4.2.10 Usage with limited cognition, language or learning | Supports | What cannot be undone asks first, sign-outs are announced, and refused values say why. |
| 4.2.11 Privacy | Supports | Password fields are hidden as they are typed. |
