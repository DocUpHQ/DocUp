# Analytics and page feedback

DocUp can tell you which pages your readers actually read, what they searched
for and which links are broken. It ships with all of it **switched off**, and
this page is mostly about why — because the interesting part of documentation
analytics is not the figures, it is the obligations that come with collecting
them.

## It is off, and turning it on is a decision you make as controller

Two switches, and both must be on:

| Switch | Where | Default |
|---|---|---|
| Installation | `DOCUP_ANALYTICS_ENABLED` | `false` |
| Project | **Analytics** page, per project | off |

🛑 **There is a second, independent project switch.** The Analytics page
carries *Broken-link reports* separately from *Analytics*, and the two do not
follow each other: turning measurement off leaves broken-link collection
running, and turning measurement on does not enable it. To stop all collection
for a project you must turn **both** off — or turn off
`DOCUP_ANALYTICS_ENABLED`, which is the one control that stops everything at
once for every project.

Broken-link reports are not visitor-linked (there is no hash in that table at
all), which is why they are a separate decision rather than part of the same
one.

The asymmetry runs one way. A project administrator can turn measurement off
for their own project at any time, and cannot turn it on for an installation
whose operator has not. If the installation switch is off, the project switch
does nothing and the project's Analytics page says so — so that an
administrator who sees no data is not left guessing whether the feature is
broken.

Both directions of the project switch are written to the audit log, because
"analytics was on for this project in March" is a fact somebody may have to
establish later.

### DocUp does not claim this is consent-free

You will read, in other products' marketing, that cookieless analytics needs no
consent. DocUp does not say that, and the reason is not caution:

- EDPB Guidelines 2/2023 v2.0 place cookieless and IP-derived designs inside
  **ePrivacy Article 5(3)**. Distributing a pixel is storage "at the very least
  through the caching mechanism of the client-side software", and IP-only
  tracking triggers 5(3) where the address originates from terminal equipment.
- So whether a lawful basis exists for your installation is a question about
  **your** purposes, **your** jurisdiction and **your** notices. It is not a
  property of the software, and a product that answered it for you would be
  answering it wrong for somebody.

There is deliberately no setting named `exempt` anywhere in DocUp. The consent
mode is called `assumed`, and what it means is that **you** are asserting a
lawful basis established elsewhere — not that DocUp agrees one exists.

## The audience-measurement profile

Several regulators publish an exemption or simplified-treatment profile for pure
audience measurement; CNIL's is the best known. DocUp's design meets its
conditions, and this table is what you would quote if you were asked. 🛑 Meeting
the conditions is necessary and not sufficient: the profile also requires that
you have assessed it for your own installation.

| Condition | How DocUp meets it |
|---|---|
| Purpose limited to audience measurement for a single publisher | The rollups are per project, readable only through that project's own Analytics page. There is no export, no cross-installation aggregation and no telemetry to DocUp |
| Anonymous statistics only | Every figure is a count. There is no per-reader view, no session replay and no way to ask what one visitor did |
| No cross-site identifier | The visitor hash is salted per installation per day and is meaningless anywhere else, including on another project in the same installation |
| No cross-referencing | Nothing joins the analytics tables to accounts, readers, audit entries or each other |
| Identifier lifetime ≤13 months, not extended by later visits | **One day of use.** A given day's salt produces identifiers only for that UTC day, and later visits never extend one. The salt is destroyed by the nightly job at 03:50 UTC the *following* day, so for roughly 28 hours a known address can still be turned back into that day's identifier — after which it cannot. That is the salt's lifetime, not the rows': the stored rows keep their hash until the purge, so the within-day grouping described below remains possible for as long as they are retained. Far inside 13 months either way |
| Last-byte IP truncation | IPv4 addresses lose their last byte (a /24). IPv6 addresses lose their last **eight** bytes (a /64) — see below |
| Retention ≤25 months | 90 days by default, and the configured value is clamped to 760 days whatever you set |
| A free objection mechanism | `Sec-GPC: 1` and `DNT: 1` are both honoured for **visitor-linked measurement** — page views, search queries and page feedback — always, and cannot be switched off. Broken-link reports are the stated exception: they carry no visitor identifier, so there is no linkage to object to, and a 404 is still counted. Turn the project's *Broken-link reports* switch off to stop that too |

### IPv6 loses more than its last byte

§8.17.2's condition is written for IPv4, where the last byte is the host part.
An IPv6 address's last **eight** bytes are the interface identifier, which under
SLAAC is derived from the hardware address or randomised per prefix — and either
way it identifies one device rather than a network. Truncating only the last
byte would leave 56 bits of device identity in the hash input.

So DocUp truncates IPv6 to its /64 prefix. That is stricter than the condition
asks for, in the direction the condition exists to protect.

## What is stored, and what is not

🛑 There is **no IP column, no user-agent column and no cookie column** in any
analytics table. Not a hashed one, not a truncated one, not a commented-out one.
A schema test asserts it, so the claim stays true rather than becoming
documentation.

What exists is four tables of daily rollups:

| Table | One row per | Holds |
|---|---|---|
| `page_views` | day, project, domain, path, visitor | a view counter |
| `search_queries` | day, project, redacted query, visitor | a search counter, and how many results it found |
| `page_feedback` | day, project, path, visitor | one boolean |
| `broken_links` | day, project, path, referrer | a hit counter, **and no visitor at all** |

The "visitor" in those keys is
`HMAC-SHA256(today's salt, project id + truncated address)`. It exists so that
*unique visitors* can be counted and so that one person searching the same thing
forty times is one opinion rather than forty.

🛑 **What it does and does not bound, stated precisely**, because "not a
profile" was too strong and an operator may have to answer for the difference:

- **Across days: no linkage.** Tomorrow the same reader hashes to an unrelated
  value, and once that day's salt is destroyed nothing can re-link them. This is
  the guarantee that matters and it holds.
- **Across projects: no linkage.** The project's id is part of the hash input,
  so one reader is a different identifier in every project on the installation.
- **Within one day, in one project: there IS linkage, by construction.** A
  reader who opens three pages produces three `page_views` rows carrying the
  same hash, and grouping on it recovers the set of pages that visitor read
  that day. Counting unique visitors is not possible without that, which is why
  the hash is in the key at all — but it means a day's rows are a
  single-day, single-project reading history, and you should describe them that
  way rather than as unlinked counts.

### The salt is destroyed, not archived

The nightly job rotates the salt before it purges anything. The old salt is
`DELETE`d — there is no `superseded_at`, no history table and nowhere in the
schema for a rotated salt to be kept.

🛑 **That claim is about the live database, and your backups are the
boundary.** A backup taken before rotation contains both `analytics_salts` and
the rollup rows of the same day, so restoring it restores the link this job
exists to destroy. Nothing DocUp does can reach inside a backup you hold.

So if your retention promise depends on destruction — and the paragraph below
says why it does — your backup retention has to be part of that promise.
Either keep database backups for no longer than you keep the analytics
themselves, or treat a restored backup as re-creating personal data you had
told people was gone.

🛑 This is the design decision with the sharpest consequence, so it is worth
stating plainly: **DocUp cannot erase one reader's analytics data, and that is
the point.** A subject-access or erasure request about yesterday's page views
cannot be fulfilled, because nothing in the installation can identify which
rows belong to whom. Keeping that ability would mean keeping the salt, which
would mean keeping the link that makes the rows personal data in the first
place.

## Search queries are redacted before they are stored

Readers type things into search boxes that they did not mean to publish: an
email address, a bearer token, a customer name, occasionally a password aimed at
a login form on another tab. DocUp rewrites what it recognises **before the row
is written**:

| Typed | Stored |
|---|---|
| `errors for alice@example.com` | `errors for [email]` |
| `eyJhbGciOi…` (a JWT) | `[token]` |
| `why does https://internal.corp/x fail` | `why does [url] fail` |
| `timeout from 203.0.113.9` | `timeout from [ip]` |
| `order 4111111111111111` | `order [number]` |

🛑 **Redaction before storage, not before display.** A display filter is
undone by a database dump, a backup restore, a replica, a binlog read or a
support engineer with a SQL console. A column that never held the value is
unaffected by all five.

And the honest limit: this catches **shapes**, not meanings. `is john smith
still on the account team` contains a name that no pattern can recognise, and it
will be stored as typed. The k-anonymity threshold below is the second line of
defence for exactly that case, and neither line is a reason to treat the search
query report as safe to paste into a public ticket.

### A query fewer than five visitors searched is never shown

Reports suppress any query unless **five or more distinct visitors searched it
on one UTC day** — not five searches, and not five visitors spread across the
reporting window. One person searching their own medical condition forty times
is one visitor **from one network**, and a threshold that counted searches
would publish it on the fortieth. The network qualifier is load-bearing; see
below.

🛑 **The day is the boundary, and it has to be.** Visitor identifiers
rotate daily, so the same reader is a different identifier tomorrow: counting
"distinct visitors" across a 28-day window would count one determined person
as 28 people and publish their query. A cross-window visitor total is not a
figure this installation can produce, which is why the Analytics page reports
**peak visitors per day** for a query rather than a total for the window.

🛑 **What the threshold actually counts, stated because the difference
matters.** A "visitor" here is one truncated network per day — a /24 for IPv4,
a /64 for IPv6 — and not a person. That is forced by the truncation above, and
the truncation is the privacy property, so this is not a defect to be fixed;
counting people would require keeping what this design exists to discard.

It cuts both ways and the unhelpful direction is worth knowing:

- One person searching from one network forty times is one visitor. That is
  the protection working, and it is the common case.
- One person who searches from mobile data, then office wi-fi, then home, is
  **three** visitors on that day. So a query can clear a threshold of five
  without five people having searched it — five networks is enough, and one
  determined person with enough networks can release their own query.
- Conversely a household, an office or a NAT gateway behind one address is one
  visitor however many people are behind it, so the threshold is *harder* to
  clear there than the number of readers suggests.

The floor of five is set against the first case, which is the one that
produces the disclosure an operator would regret. If you need a stronger
guarantee than "five networks", raise `DOCUP_ANALYTICS_K_ANONYMITY` — there is
no setting that turns network buckets into people, and a product claiming one
would be lying.

The floor is five and `DOCUP_ANALYTICS_K_ANONYMITY` can raise it but not lower
it. A value of 1 is not a threshold; it is the feature switched off while the
configuration still claims it is on. Your project's Analytics page states the
threshold in force **and how many queries it withheld**, so a short list is
visibly short rather than mistakeable for an empty one.

## Consent is asserted by the reader's browser and checked by DocUp

This is a boundary worth understanding before you rely on it.

Consent is state held in the reader's browser by **your** consent-management
platform. A server cannot observe it, so DocUp cannot establish it — what DocUp
can do, and does, is refuse to record anything visitor-linked until the client
asserts it. One rule, stated once:

> In `required` mode, a request contributes to a visitor-linked rollup only if
> the client asserted consent for it.

DocUp defines a contract and the chrome runtime enforces it:

```
DOCUP_ANALYTICS_CONSENT_MODE=required     # the default
DOCUP_ANALYTICS_CONSENT_SIGNAL=docupAnalyticsConsent
```

In `required` mode the runtime sends nothing unless `window.docupAnalyticsConsent
=== true` at the moment of the event. Strictly `true`: a platform that writes
the string `pending` has not consented, and `'no'` is truthy. Point the signal
name at whatever global your consent platform already sets.

🛑 A documentation site with no consent platform therefore records **nothing
visitor-linked** — no page views, no page feedback and no search queries. That
is the failure direction, and it is the one you want.

The assertion reaches DocUp in two shapes, because the two kinds of request are
not alike:

- **Page views and page feedback** are sent by the beacon, a request that exists
  only to measure. The runtime does not send it without consent, so its arrival
  is the assertion.
- **Search queries** are recorded by the server when a search answers, because
  the query must be redacted before it is stored and the server is the only
  place that holds it unredacted. A search is a request the reader made to get
  an answer, so it is sent whether or not they consented — the chrome therefore
  carries the assertion on it as `consent=1`, and without that parameter the
  search is answered in full and recorded nowhere.

🛑 **A search always answers.** Consent decides whether it is counted, never
whether it is served. A reader who refuses your consent dialog gets identical
results, and so does an API client, a script or anything else that has never
heard of the parameter — answered in full, counted by nothing.

**Broken-link reports are outside consent**, and this is the one exception, so
it is stated rather than implied. They are recorded without a consent assertion
and without the objection headers, because the row holds no visitor identifier
at all: a project, a day, the missing path, the trimmed referring URL and a
counter. It records which *document* links to which missing *document*, and
there is nothing in it about a reader to consent to. The two analytics switches
still gate it.

🛑 **Only the document's own origin may assert.** A search URL is a plain `GET`,
so any page on the internet can cause a reader's browser to fetch one — and
without this rule a third-party page could attach `consent=1` and have *your
reader's* truncated network recorded against a query that reader never typed.
DocUp therefore accepts the assertion only when the browser reports the request
as coming from the document's own origin, using a header (`Sec-Fetch-Site`) that
page scripts are forbidden to set or remove.

Two consequences worth knowing:

- A **sibling documentation host** cannot assert for its neighbours. Your
  projects share a registrable domain and built documentation is
  attacker-controlled HTML, so "same site" is not "same project" here.
- A browser that does not send that header records no search queries. Chrome has
  sent it since 76, Firefox since 90 and Safari since 16.4, all older than the
  browsers DocUp supports — so this costs you an uncounted search from a reader
  on a browser outside that window, and never a wrong figure.

🛑 And the limit, stated rather than implied: an assertion forged by hand still
bypasses this, because the check can only ever be a claim the client makes. A
forged "I did not consent" merely suppresses measurement, which costs you a
number and costs nobody any privacy. A forged "I consented" records something
that should not have been recorded, and what bounds it is the rollup shape: a
counter on one row per day, project, page-or-query and visitor, from which
nothing is learned, nothing is disclosed, no private version is reachable and no
per-reader record is created, because no such record exists to create.

In `assumed` mode the runtime sends without checking a signal, and you are
asserting a lawful basis established elsewhere.

## Bots are excluded, and that is not a setting

Traffic figures with crawlers in them are not traffic figures, so user-agent
based bot filtering is always on. `matomo/device-detector` identifies crawlers,
and DocUp additionally discards HTTP libraries — `curl`, `wget`,
`python-requests`, `Go-http-client` — which device-detector classifies as
libraries rather than bots. A request with no user agent at all is treated as a
bot: no browser omits one.

🛑 **No GeoIP database ships in any DocUp image, and there is no setting to add
one.** GeoLite2 requires an account and a licence key, caps at 30 downloads a
day, forbids redistribution without written consent and requires destroying
superseded databases within 30 days — so a self-hosted product that bundled one
would be redistributing it on every `docker pull`. There are no country, city or
region figures, and there is nowhere to put them.

## The day boundary is UTC

Every rollup is keyed by a **UTC** day, regardless of your installation's
timezone or your readers'.

🛑 **Changing it later breaks historical comparability.** If a future version
let you pick a boundary, the rows written before the change and the rows written
after it would be bucketed differently, and a year-on-year comparison would be
comparing two different definitions of "day" without saying so. That is why the
boundary is fixed rather than configurable: a figure whose meaning changed
silently in March is worse than a figure in the wrong timezone.

For most installations the practical effect is that "today" in the dashboard
starts at midnight UTC, so a European afternoon and a Californian morning fall
on the same analytics day.

## Retention and the nightly job

```
DOCUP_ANALYTICS_RETENTION_DAYS=90    # the default; clamped to 1–760
```

One scheduled command does both halves of retention:

```
php artisan docup:analytics-retention
```

It runs at 03:50 UTC on the standard schedule, and prints what it did:

```
  retention 90 days, UTC day boundary (§8.17.4)
  1 rotated visitor salt(s) DESTROYED, not archived (§8.17.3)
  page_views       4821 row(s) purged
  search_queries    137 row(s) purged
  page_feedback       9 row(s) purged
  broken_links       22 row(s) purged
```

With a 90-day retention, today and the 89 days before it are kept, and the 91st
day back is the first one deleted. The salt is rotated **before** the purge: if
the purge fails, a day of rollups kept one night too long is a retention overrun
of hours, whereas a salt left alive because an unrelated `DELETE` failed is a
re-identification window.

🛑 The command **fails** (non-zero exit) if it hits its per-run batch ceiling
with work remaining, because that is the one outcome that silently leaves
personal data past its retention. If you see that warning, the job has not been
running — check your scheduler before you raise the ceiling.

Setting the retention above 760 days does not raise it. The value is clamped and
the clamp is reported by `docup:doctor`, so you are not left quoting a number in
a privacy notice that the software is not honouring.

## What a reader sees

With measurement on, a documentation page gets one extra control at the end:
**Was this page helpful?** with a Yes and a No. One answer per reader per page
per day, and the answer is recorded only if consent allows it — a reader whose
answer is dropped is told it was not recorded rather than thanked for it.

Broken links need nothing from the reader. DocUp records a 404 and the `Referer`
that led to it on the server, which is why the report tells you both halves: the
page that is missing, and the page that still points at it. The referrer's query
string, fragment and userinfo are discarded before storage. A refusal under your
reader policy is **not** recorded as a broken link — otherwise the report would
become a list of your own private pages.

🛑 **The referrer's PATH is kept, and it is worth knowing what that means.**
Dropping it would leave "a link on some page of intranet.example is broken",
which nobody can act on, so the path is the part that makes the report useful.
But a path is not always innocuous: a reader arriving from
`https://intranet.example/tickets/4521/comments` or
`https://crm.example/accounts/8831` leaves that path in your `broken_links`
table, where your project administrators can read it. Those identifiers belong
to the linking site, not to DocUp, and DocUp cannot tell a ticket number from a
version number.

Two consequences for you as controller:

- Your broken-link report may contain third-party context you did not collect
  deliberately. It is covered by the same retention as everything else here and
  destroyed with it, but it is in scope for a disclosure request against your
  installation while it exists.
- If that is unacceptable for your deployment, the control is the project's
  *Broken-link reports* switch. There is deliberately no partial setting: a
  redactor over referrer paths would also eat legitimate path segments, and a
  report you cannot trust to be complete is worse than one you chose not to
  collect.

## What is deliberately absent

| Not here | Why |
|---|---|
| Per-reader or per-session views | §8.17.3 permits daily rollups only. There is no table to put them in |
| Real-time figures | The rollup is the storage. A live view would need the hit stream the design does not keep |
| Country, city or region | No GeoIP database ships, by requirement |
| Referrer figures for page views | Only broken links keep a referrer; a referrer on every view is a browsing-history fragment |
| Data export or an analytics API | Would turn a k-anonymous report into a dataset, which is the opposite of the threshold's purpose |
| Any claim that this is consent-exempt | See the top of this page |
