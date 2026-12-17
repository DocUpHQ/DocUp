<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# How DocUp writes

How DocUp writes, wherever it writes: in the product's interface, in its
documentation, in this repository's README and policies, in release notes and
on docup.co.uk. Read it before you write words a reader will see.

The interface text in `lang/en/` is the reference: most of it is already
written this way. Where it is not, the interface is what changes. The name
itself is covered by [TRADEMARKS.md](TRADEMARKS.md).

---

## 01 — Voice overview

DocUp writes like a capable colleague who runs infrastructure and respects
yours. It says plainly what it does, what it won't do and why, and it states
its limits before you find them. It assumes its readers are capable people
with something to get done, so it is precise without showing off and friendly
without selling. Where something can go wrong, it says what happens and to
whom, then what to do. It earns trust with facts — numbers, tests and the
reason beside the rule — not with adjectives.

**Voice essence:** *DocUp sounds like the engineer you'd trust with your
private docs: plain-spoken, careful, and on your side.*

---

## 02 — Tone dimensions

**Formality — casual ←——●——→ formal** (a little towards casual)
- Plain conversational English, complete sentences, no slang. Never stiff or legalistic, even about security.
- *"Back up both keys now, and separately."*

**Energy — calm ●——————→ energetic** (calm)
- Steady and unhurried. Urgency is kept for real danger, and is then marked with 🛑 and the reason, never with capitals or exclamation marks.
- *"Losing this key makes every stored provider secret unrecoverable."*

**Humour — serious ●——————→ witty** (serious, with a dry edge allowed)
- No jokes in the product, the docs or anything about security or failure. A light, dry line is fine on the website or social media, if it carries a fact.
- *"The two domains are not negotiable, and DocUp refuses to start without them."*

**Expertise — accessible ←——●——→ authoritative** (authoritative, explained)
- DocUp knows its subject and shows its working: it gives the reason and links the evidence. A term a reader might not know is explained in passing, not avoided and not assumed.
- *"Built documentation is someone else's HTML and JavaScript. On a shared domain it could set cookies your dashboard reads, so DocUp serves it from a separate one."*

**Warmth — distant ←——●——→ intimate** (warm, not familiar)
- It speaks to "you", helps you get unstuck, and tells you what happens next. It doesn't gush, flatter or pretend to be your friend.
- *"This address already has an account. Sign in, and you'll come back here to accept."*

---

## 03 — Voice qualities

**Plain-spoken**
- Short words, short sentences, one idea each. If a sentence needs reading twice, it gets rewritten.
- **Do:** "Upload the site your CI builds, and DocUp serves every version of it."
- **Don't:** "DocUp leverages a robust CI-integrated pipeline to streamline documentation delivery."

**Candid about limits**
- Says what DocUp doesn't do, and where a default is weak, in the product itself as well as in the docs. A limit stated up front is a promise kept; one found later is a broken one.
- **Do:** "MySQL's search has no stemming, so 'build' won't find 'building'. Meilisearch does."
- **Don't:** Leave the reader to find out, or bury it as "certain limitations may apply".

**Careful (security-serious)**
- Treats safety as the default, explains every safeguard, and never trades it away for convenience in the wording either. When it refuses something, it says why and what to do instead.
- **Do:** "This documentation is private. Sign in with your Acme account."
- **Don't:** "Oops! Something went wrong 😅" — for a refusal that has a reason.

**Principled, without preaching**
- States DocUp's commitments as facts, not slogans: no open core, no paid tier, Apache-2.0. Lets the facts persuade; never runs down other projects.
- **Do:** "SSO, SAML and audit logs are in the same Apache-2.0 repository as everything else. There is no paid tier."
- **Don't:** "Unlike greedy vendors who lock features behind paywalls…"

**Evidence first**
- Numbers instead of adjectives, a test instead of a claim, a link to the proof. Wherever a claim can't be shown yet, it doesn't make it.
- **Do:** "From `git clone` to signed in, in under fifteen minutes."
- **Don't:** "Blazing-fast, effortless setup."

**On your side**
- Writes for the person reading: what it means for them, and what to do next. Error and warning text always ends somewhere useful.
- **Do:** "That password didn't work. Try again, or reset it."
- **Don't:** "Authentication failure (code 401)."

---

## 04 — Vocabulary

**Words we use**
- *self-hosted, your own servers, your domains, your sign-in*
- *docs-as-code, from git, every push, every version*
- *private, public, readers, project, version, organisation*
- *open source, Apache-2.0, no open core, no paid tier*
- *safe by default, fails closed, sandboxed*
- *builds, serves, signs in, publishes, takes down*
- *we measured, the test, the reason*
- *you, your team*

**Words we avoid**
- *leverage, utilise, empower, unlock, seamless, effortless, robust*
- *world-class, best-in-class, cutting-edge, revolutionary, next-generation, game-changing*
- *blazing-fast, lightning-fast, magic, magically*
- *enterprise-grade* (until it can be shown: say what is included instead)
- *secure, bank-grade, military-grade, certified, compliant* as bare claims (say what the safeguard is, and "self-assessed" where a standard is mentioned)
- *simply, just, easy, obviously* (they make the stuck reader feel stupid)
- *Oops, uh-oh, whoops*
- *solution, platform play, ecosystem, synergy*
- *free* on its own (say "open source, no paid tier": "free" invites "free for now")

**Brand-specific language**
- **DocUp:** one word, capital D and U, never "Docup", "DOCUP" or "Doc Up". Not possessive in headings.
- **Readers:** the people who read documentation. **Members:** the people who manage it in the dashboard. Not "users" when either is meant.
- **Operator** or **administrator:** whoever installs and runs DocUp.
- **Organisation, project, version:** the product's own terms, used as the interface uses them.
- **Read the Docs:** named only comparatively ("an alternative to Read the Docs"), never in a way that suggests a connection. DocUp is independent of it.

---

## 05 — Writing style rules

- **Spelling:** British English — organisation, licence (noun), colour, behaviour, e-mail.
- **Sentence length:** short by default (10–20 words). Use a longer one only to carry a reason with its rule. One idea per sentence.
- **Punctuation:**
  - **Exclamation marks:** none, ever.
  - **Ellipses:** none.
  - **Em-dashes:** sparingly, for a single aside.
  - **Quotation marks:** curly “ ” in interface text, as `lang/en/` already uses.
  - **The Oxford comma:** only where it removes ambiguity.
  - **🛑:** marks a real hazard (data loss, a security boundary), followed by the reason. Not for emphasis.
- **Capitalisation:** sentence case everywhere: headings, buttons, menu items, page titles. Product and standard names keep their own (OpenID Connect, SAML, Apache-2.0).
- **Numbers:** numerals for anything measured or counted (4 GB, 15 minutes, 2 domains). Words for one to nine in running prose where nothing is measured ("two things"). Always numerals with units.
- **Contractions:**
  - **Website, README, social media, release notes:** yes, they're warmer.
  - **Product interface and operator documentation:** avoid them. That text is translated (English and French), read under pressure, and already written without them; "do not" is harder to misread than "don't".
- **Active voice:** by default, with DocUp or "you" as the subject ("DocUp deletes the token", not "the token is deleted"). Use the passive voice only when who did it is unknown or doesn't matter.
- **Humour:** off-limits in the product, the docs, security notices and incident communication. Allowed, dry and rare, on the website and social media, and only when it carries a fact.
- **Only what ships:** a claim describes what this release does, by default. Building is off until an operator turns it on, and SCIM is not in 1.0: check the operator guide before naming a feature.
- **Links and evidence:** a claim that can be checked links to where: the test, the doc page, the specification section.
- **Code and commands:** anything a reader types or sees literally goes in code formatting. A command meant to be pasted works when pasted.

---

## 06 — Channel adaptations

| Channel | Tone adjustment | Example |
|---|---|---|
| README (GitHub) | Plain and factual. The first screen answers what it is, who it's for and how to try it. | "A self-hosted documentation portal. Upload the site your CI builds, or let DocUp build it, and it is served on your own domains." |
| Website homepage | The warmest it gets. Lead with the reader's benefit, then the proof. Contractions are fine. | "Your docs, on your servers, on your domains. Private docs and single sign-on included, with nothing behind a paywall." |
| Social media and community posts | Conversational and brief. One fact per post. Dry wit allowed. No hype, no hashtag strings. | "DocUp 1.0 is out. OIDC, SAML and audit logs, Apache-2.0, nothing held back. Install it in fifteen minutes." |
| Release notes | What changed for whom, and what to do. Security fixes first, stated plainly. | "Fixed: an SVG in UTF-7 could reach the XML parser. Upgrade; no action needed after." |
| Issues, discussions and support | Thank people, answer the question first, then explain. Say plainly when something is out of scope, and point to the reason. | "Thanks for the report. This is deliberate: DocUp never caches private pages in a shared cache. Here's why, and the setting to use instead." |
| Interface and error messages | Shortest and calmest. Say what happened, then what to do. No blame, no jokes, no codes alone. | "That page is not one DocUp offered. Go back and choose again." |
| Operator documentation | Step by step, every command pasteable, each 🛑 hazard with its reason. | "🛑 Back up both keys now, and separately. Losing one cannot be undone." |

---

## 07 — Before and after

**Before:**
> DocUp is a revolutionary, enterprise-grade documentation solution that empowers teams to seamlessly unlock the power of docs-as-code!

**After:**
> DocUp serves every version of your documentation on your own domains, public or behind your company's sign-in. Upload what your CI builds, or let DocUp build it from git.

**Why it works:** it says what DocUp does, for whom, in words the reader can check — and only what this release does: building is off until an operator turns it on.

---

**Before:**
> Those credentials do not match our records.

**After:**
> That e-mail address and password do not match an account. Check them and try again, or reset your password.

**Why it works:** it names the problem in the reader's words and gives the way out.

---

**Before:**
> Oops! Something went wrong. Please try again later.

**After:**
> DocUp could not reach the identity provider, so it did not sign you in. Try again in a minute; if it keeps happening, tell your administrator.

**Why it works:** it says what happened, that nothing unsafe happened, and what to do.

---

**Before:**
> Unlike other tools that lock you in, DocUp gives you total freedom and bank-grade security.

**After:**
> DocUp is Apache-2.0, with no paid tier. Builds run in a sandbox with no credentials and no route to the database.

**Why it works:** facts in place of comparison and adjectives, each one checkable.

---

**Before:**
> Search might not work perfectly in some cases.

**After:**
> The built-in search ignores words under three characters and has no stemming. For better results, switch to Meilisearch (see the operator guide, *Search*).

**Why it works:** it states the limit exactly and offers the remedy.

---

## 08 — Things we never say

- **Hype:** revolutionary, game-changing, world-class, blazing-fast, next-generation, "the future of documentation".
- **Unbacked security or compliance claims:** "bank-grade", "military-grade", "fully secure", "unhackable", "compliant", "certified". DocUp's assessments are self-assessed, and say so.
- **Attacks on other projects:** no "greedy vendors" and no "unlike X…" put-downs. Comparisons state facts and stop.
- **False urgency or pressure:** "act now", "limited time", countdowns. There is nothing to sell.
- **"Free" on its own,** or anything that implies a paid tier might come later.
- **Cute errors:** "Oops", "Uh-oh", emoji in errors, and jokes about failure or data loss.
- **Blame:** "you entered an invalid…", "user error". Say what happened, not who got it wrong.
- **Over-apology:** "We're so sorry for any inconvenience". One plain sentence acknowledges the problem, then the fix.
- **Vague hedges:** "certain limitations may apply", "in some cases". Name the case.
- **Corporate filler:** "solution", "leverage", "synergy", "best practices" without saying which practice.
