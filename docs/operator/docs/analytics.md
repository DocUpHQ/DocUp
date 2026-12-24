# Analytics and page feedback

DocUp can tell you which pages readers read, what they searched for, whether a
page helped them, and which links are broken. All of it is **off** by default.
This page explains how to turn it on, what DocUp stores, and the obligations
that come with collecting it, which matter more than the figures.

## Before you turn it on

Turning analytics on is a decision you make as the **controller** of your
readers' data, in the GDPR's sense.

You will read in other products' marketing that cookieless analytics needs no
consent. DocUp does not say that:

- **The EDPB's Guidelines 2/2023 (v2.0)** place cookieless and IP-based
  measurement within Article 5(3) of the ePrivacy Directive. Even a tracking
  pixel is stored, "at the very least through the caching mechanism of the
  client-side software", and measurement based on IP addresses is covered where
  the address comes from the reader's device.
- **So whether you have a lawful basis** depends on your purposes, your
  jurisdiction and your privacy notices. It is not a property of the software,
  and software that answered it for you would answer it wrongly for someone.

DocUp has no setting called "exempt". Its consent mode that does not wait for a
consent platform is called `assumed`: it means **you** are stating that you
have a lawful basis, established elsewhere, not that DocUp agrees you have one.

## Turn on analytics

Analytics needs two switches, and both must be on:

1. **For the installation**, in `.env`: `DOCUP_ANALYTICS_ENABLED=true`. Then run
   `docker compose up -d`.
2. **For each project**: open the project in the dashboard, select
   **Analytics**, and under **Measurement**, select **Record page views,
   searches and page feedback.** Select **Save**.

    Or by script, with a token that holds `project.update`. Send both
    switches:

    ```bash
    curl -X PATCH https://docs-admin.example.com/api/v3/projects/$PROJECT/analytics -H "Authorization: Bearer $DOCUP_TOKEN" -H 'Content-Type: application/json' -d '{"analytics_enabled": true, "broken_link_reports_enabled": false}'
    ```

🛑 **Broken links have a separate switch**, **Record broken links.**, on the
same page, and the two do not follow each other. Turning measurement off leaves
broken-link reports running, and turning measurement on does not start them. To
stop everything for a project, turn **both** off. To stop everything for every
project at once, set `DOCUP_ANALYTICS_ENABLED=false`. Broken-link reports hold
no visitor identifier at all, which is why they are a separate decision.

A project administrator can turn measurement off at any time, but cannot turn
it on where the installation's switch is off. In that case, the project's
**Analytics** page says so, so that an administrator who sees no data knows the
feature is not broken.

The audit log records every change to a project's switches, because "analytics
was on for this project in March" is a fact someone might need to establish.

## Consent

Consent is held in the reader's browser by **your** consent platform. A server
cannot see it, so DocUp cannot establish it. What DocUp does is refuse to record
anything linked to a visitor until the browser says the reader consented:

```dotenv
DOCUP_ANALYTICS_CONSENT_MODE=required
DOCUP_ANALYTICS_CONSENT_SIGNAL=docupAnalyticsConsent
```

`required` is the default. In `required` mode, DocUp's chrome sends nothing
unless `window.docupAnalyticsConsent === true` when the reader acts. It must be
exactly `true`: a platform that writes the text `pending` has not consented, and
`'no'` would otherwise count as yes. Set the signal's name to whatever your
consent platform already sets.

🛑 **A site with no consent platform records nothing linked to a visitor**: no
page views, no page feedback and no searches. That is the safe direction to
fail in.

In `assumed` mode, DocUp records without waiting for a signal, and you are
stating a lawful basis established elsewhere.

### How a search is counted

Page views and page feedback are sent by a request that exists only to measure,
so the chrome does not send it without consent. A search is different: the
server records it, because the query must be redacted before it is stored, and
only the server sees it unredacted. So the chrome adds `consent=1` to a search
when the reader has consented.

🛑 **A search always answers.** Consent decides whether it is counted, never
whether it is answered. A reader who refuses consent gets the same results,
and so does an API client or a script, which is answered in full and counted by
nothing.

🛑 **Only the page's own site can give consent for a search.** Any page on the
internet can make a reader's browser fetch a search address. Without this rule,
another site could add `consent=1` and have your reader's network recorded
against a search they never typed. So DocUp accepts `consent=1` only when the
browser's `Sec-Fetch-Site` header says the request came from the page's own
site. Page scripts cannot set or remove that header.

- **Another documentation host cannot give consent for its neighbours.** Your
  projects share a registrable domain, and built documentation is HTML anyone
  could write.
- **A browser that does not send the header records no searches.** Chrome has
  sent it since version 76, Firefox since 90 and Safari since 16.4, all older
  than the browsers DocUp supports.

🛑 **Page views and feedback follow the same rule.** DocUp records one only
when `Sec-Fetch-Site` says the page's own site sent it, and only for a page the
published build holds. Another site cannot make your readers' browsers record
views, and a script cannot fill the tables with pages that do not exist.

A consent signal forged by hand still gets through, because it can only ever be
something the browser claims. A forged "no" costs you a number. A forged "yes"
records one count on one row for one day, from which nothing about a reader can
be learned.

**Broken links are recorded without consent**, because the row holds nothing
about a reader: a project, a day, the missing page, the page that linked to it
and a count. The project's switch still decides whether they are recorded.

## What DocUp stores

🛑 There is **no IP address, user-agent or cookie column** in any analytics
table: not hashed, not truncated, not anywhere. A test checks the database
schema to keep that true.

DocUp keeps four tables of daily totals:

| Table | One row for each | Holds |
|---|---|---|
| `page_views` | Day, project, domain, page and visitor | A count of views |
| `search_queries` | Day, project, redacted search, visitor, and whether a reader or an AI agent searched | A count of searches, and how many results they found |
| `page_feedback` | Day, project, page and visitor | One yes or no |
| `broken_links` | Day, project, page and linking page | A count, and **no visitor at all** |

The "visitor" is `HMAC-SHA256(today's salt, project id + truncated address)`. It
exists so that DocUp can count unique visitors, and so that one person searching
the same thing 40 times counts as one opinion, not 40.

🛑 **What the visitor hash does and does not prevent:**

- **Across days, nothing links a visitor.** Tomorrow the same reader has an
  unrelated hash, and once today's salt is destroyed, nothing can link the two.
  This is the guarantee that matters, and it holds.
- **Across projects, nothing links a visitor.** The project is part of the hash,
  so one reader has a different hash in every project.
- **Within one day and one project, a visitor is linked, by design.** A reader
  who opens three pages makes three rows with the same hash, so grouping by it
  shows which pages that visitor read that day. Unique visitors cannot be
  counted otherwise. So describe a day's rows as a one-day, one-project reading
  history, not as unlinked counts.

### The salt is destroyed, not archived

Each night, DocUp replaces the salt before it removes old rows, and deletes the
old salt. There is nowhere in the database where an old salt could be kept.

🛑 **That is true of the live database, and your backups are the limit.** A
backup taken before the salt was replaced holds both the salt and that day's
rows, so restoring it restores the link the nightly job destroyed. Either keep
database backups no longer than you keep analytics, or treat a restored backup
as re-creating personal data you told people was gone.

🛑 **DocUp cannot erase one reader's analytics, and that is the point.** A
request to erase or disclose yesterday's page views for one person cannot be
met, because nothing in the installation can tell which rows are whose. Being
able to would mean keeping the salt, and keeping the very link that makes the
rows personal data.

## The audience-measurement exemption

Several regulators publish an exemption, or a lighter treatment, for pure
audience measurement. CNIL's is the best known. DocUp's design meets its
conditions, and this table is what you would quote if asked. 🛑 Meeting the
conditions is necessary but not enough: the exemption also needs you to have
assessed your own installation.

| Condition | How DocUp meets it |
|---|---|
| Only measuring the audience, for one publisher | Totals are per project, and readable only on that project's **Analytics** page. There is no export, no total across installations, and nothing sent to DocUp's makers. |
| Anonymous statistics only | Every figure is a count. There is no view of one reader, no session replay, and no way to ask what one visitor did. |
| No identifier across sites | The visitor hash is salted for each installation and each day, and means nothing anywhere else, even in another project on the same installation. |
| No cross-referencing | Nothing joins the analytics tables to accounts, readers, the audit log or each other. |
| An identifier lasts at most 13 months, and visits do not extend it | **One day.** A day's salt makes identifiers for that UTC day only. The nightly job at 03:50 UTC destroys it the day after, so for about 28 hours a known address could still be turned into that day's identifier, and never after. The stored rows keep their hash until they are removed, so the grouping within one day stays possible for as long as they are kept. |
| The last byte of the IP address removed | IPv4 addresses lose their last byte, leaving a /24. IPv6 addresses lose their last **eight** bytes, leaving a /64. |
| Kept for at most 25 months | 90 days by default, and never more than 760 days, whatever you set. |
| A free way to object | DocUp always honours `Sec-GPC: 1` and `DNT: 1` for page views, searches and page feedback, and you cannot turn that off. Broken-link reports are the exception, because they hold no visitor: turn off the project's **Record broken links.** to stop them. |

### Why IPv6 loses more than its last byte

The condition is written for IPv4, where the last byte identifies the host. In
IPv6, the last **eight** bytes identify the device: derived from its hardware
address, or chosen at random for each network. Removing only the last byte
would leave 56 bits that identify one device. So DocUp keeps only the /64
network, which is stricter than the condition, in the direction it exists to
protect.

## Searches are redacted before they are stored

Readers type things into search boxes that they did not mean to publish: an
email address, a token, a customer's name, even a password meant for another
tab. DocUp rewrites what it recognises **before the row is written**:

| Typed | Stored |
|---|---|
| `errors for alice@example.com` | `errors for [email]` |
| `reset josé@bücher.example` | `reset [email]` |
| `eyJhbGciOi…` (a JWT) | `[token]` |
| `key AKIAIOSFODNN7EXAMPLE` (a mix of capitals and digits, 20 or more long) | `key [token]` |
| `why does https://internal.corp/x fail` | `why does [url] fail` |
| `timeout from 203.0.113.9` | `timeout from [ip]` |
| `order 4111111111111111` | `order [number]` |
| `call (555) 123-4567` | `call [number]` |

🛑 **Redacted before storage, not before display.** A filter on display is
undone by a database dump, a restored backup, a replica or someone with a
database console. A column that never held the value is safe from all of them.

The limit: redaction catches **shapes**, not meanings. `is john smith still on
the account team` holds a name no pattern can recognise, and is stored as typed.
The next safeguard catches that case, and neither is a reason to paste the
search report into a public ticket.

### A search fewer than five visitors made is never shown

Reports leave out any search that fewer than **five different visitors made on
one UTC day**: not five searches, and not five visitors across the whole report.
One person searching their own medical condition 40 times is one visitor, so a
threshold that counted searches would publish it on the 40th.

🛑 **The threshold works one day at a time, because it must.** A visitor's hash
changes every day, so counting visitors across a 28-day report would count one
determined person as 28 people. So the **Analytics** page reports each search's
busiest day, not a total for the period.

🛑 **A "visitor" here is one network, not one person.** It is one truncated
address a day: a /24 for IPv4, or a /64 for IPv6. That follows from removing
the end of the address, which is what protects readers, so it is not a fault to
fix. It cuts both ways:

- **One person searching from one network 40 times is one visitor.** That is the
  protection working, and the common case.
- **One person on mobile data, then office wi-fi, then home is three visitors**
  that day. So five networks can clear the threshold without five people having
  searched, and one person with enough networks can publish their own search.
- **An office or a home behind one address is one visitor**, however many people
  search from it, so the threshold is harder to clear there.

The threshold of five is set against the first case, which is the disclosure
you would regret. For a stronger guarantee, raise `DOCUP_ANALYTICS_K_ANONYMITY`.
You can raise it but not lower it, because a threshold of 1 is no threshold. The
project's **Analytics** page shows the threshold in force, **and how many
searches it held back**, so a short list is visibly short, not mistaken for an
empty one.

### What AI agents searched for is listed apart

When people's AI agents search your documentation through DocUp's MCP server, the
**Analytics** page lists those searches under **AI agents' searches**. A search
that found nothing is a question your documentation does not answer. These never
add to the readers' figures.

The same rules hold: analytics must be on for the project, each search is
redacted before it is stored, and one is shown only once enough different people
made it on one day. 🛑 **Here a "visitor" is the person the agent acts for**, not
a network, because an agent calls from its service's servers. One person with
five agents counts once. All the agents that use no sign-in count as one between
them, so their searches alone never reach the threshold.

## Bots are left out, always

Figures that include crawlers are not traffic figures, so DocUp always filters
bots by their user agent, with `matomo/device-detector`. It also leaves out
HTTP libraries, such as `curl`, `wget`, `python-requests` and
`Go-http-client`, and any request with no user agent, because no browser sends
none.

🛑 **No DocUp image includes a GeoIP database, and you cannot add one.**
GeoLite2 needs an account and a licence key, and forbids redistribution, so a
self-hosted product that bundled it would redistribute it with every
`docker pull`. There are no country, city or region figures.

## Days are UTC days

Every total belongs to a **UTC** day, whatever your installation's time zone or
your readers'. So "today" on the **Analytics** page starts at midnight UTC, and a
European afternoon and a Californian morning fall on the same day.

🛑 You cannot change this. If a later setting moved the day boundary, rows from
before and after the change would be counted differently, and a year-on-year
comparison would compare two meanings of "day" without saying so.

## Retention

```dotenv
DOCUP_ANALYTICS_RETENTION_DAYS=90
```

90 days is the default. Whatever you set, DocUp keeps the value between 1 and
760 days. `docup:doctor` reports when it has had to, so a privacy notice never
quotes a period DocUp is not keeping.

One scheduled job, at 03:50 UTC, replaces the salt and removes old rows. To run
it yourself:

```bash
docker compose exec app php artisan docup:analytics-retention
```

It prints what it did:

```text
  retention 90 days, UTC day boundary
  1 rotated visitor salt(s) DESTROYED, not archived
  page_views       4821 row(s) purged
  search_queries    137 row(s) purged
  page_feedback       9 row(s) purged
  broken_links       22 row(s) purged
```

With 90 days, today and the 89 days before it are kept, and the 91st day back
is the first one removed. The salt is replaced **before** rows are removed: if
the removal failed, rows kept a night too long are a short overrun, while a salt
left alive would let visitors be identified.

🛑 The job **fails**, with a non-zero exit, if it reaches its limit for one run
with work left over, because that is the one case that leaves personal data
past its retention without anyone noticing. If you see it, the job has not been
running: check the scheduler before you raise the limit.

## What a reader sees

With measurement on, each page ends with **Was this page helpful?**, with Yes
and No. A reader can answer once for each page each day, and the answer is
recorded only if consent allows. A reader whose answer is not recorded is told
so, rather than thanked.

Broken links need nothing from the reader. DocUp records each 404 and the page
that led to it, so the report shows both the missing page and the page that
still links to it. DocUp removes the linking address's query, fragment and
username before storing it. A refusal by your access rules is **not** recorded
as a broken link, or the report would list your own private pages.

🛑 **DocUp keeps the path of the linking page**, because "a link somewhere on
intranet.example is broken" is not something anyone can act on. But a path can
say more than you expect: a reader arriving from
`https://intranet.example/tickets/4521/comments` leaves that path in your report,
where your project administrators can read it. DocUp cannot tell a ticket
number from a version number.

- **The report may contain another site's details** that you did not set out to
  collect. They are kept and removed with everything else, and are covered by a
  disclosure request while they exist.
- **If that is not acceptable**, turn off the project's **Record broken links.**
  There is no partial setting: removing parts of paths would also remove
  legitimate ones, and a report you cannot trust is worse than none.

## What DocUp leaves out

| Not here | Why |
|---|---|
| Views of one reader or one session | DocUp keeps daily totals only, so there is nowhere to put them. |
| Live figures | The daily totals are all that is stored. A live view would need every request kept. |
| Countries, cities or regions | No GeoIP database ships. |
| Referring pages for page views | Only broken links keep a referring page: one on every view would be a fragment of a reader's browsing history. |

## Next steps

- [Data protection and retention](data-protection.md): what else DocUp holds,
  and how to answer a request from a reader.
- [Search](search.md): how search works, and the search report's source.
- [Reader chrome](addons.md): the chrome that sends page views and feedback.
