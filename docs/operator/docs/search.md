# Search

DocUp's search needs no extra service, and its limits are exact. This page
explains what the default search engine can and cannot find, when to switch to
Meilisearch, what DocUp indexes, and the search API.

## What the default engine cannot find

The default engine is MySQL's full-text index. It does not index words shorter
than three characters, so a search for `go` returns **no results**: not a few,
none. The word is not in the index at all, so no rewording finds it.

Nobody notices until a reader reports it, because the examples authors try,
such as `api`, `ssl` or `jwt`, are three characters or longer.

On the default engine, these searches behave as follows:

| Searching for | Returns | Why |
|---|---|---|
| `go` | Nothing | Two characters is below the shortest indexed word. |
| `the` | Nothing | A stopword: MySQL ignores 36 common words. |
| `authentcation` | Nothing | A misspelling, and there is no typo tolerance. |
| `deploying` | No match for `deploy` | There is no stemming: a word matches only itself. |
| `api` | About 100,000 results at 200,000 sections | Three characters is long enough, so a common word matches half the index. |

**In a longer search, such words are left out.** `how do I back up DocUp` finds
the sections that hold both `back` and `DocUp`, because `how`, `do`, `I` and
`up` are too short or too common to look up. A search made only of such words
still finds nothing. Every other word must be in the section, or it is not a
result.

A left-out word still helps order the results. A section that holds it beside
the word next to it, such as `back up`, comes above one that only holds `back`
and `DocUp` somewhere. It never makes a section a result, and it reorders only
the best 200 matches, so a search for a word on nearly every page is ordered
as before. A stopword such as `the` or `I` does not count.

Each project's **Search** page in the dashboard shows these limits, read from
the running database server rather than from this page. The shortest word is a
MySQL setting, so changing it changes the answer.

### Find shorter words

`innodb_ft_min_token_size` is a setting of the MySQL server, not of DocUp, and
`compose.yaml` sets it on the `db` service's command line, which wins over any
option file. To make two-character words searchable, change the flag with a
Compose file of your own, for example `compose.search.yaml`, which repeats the
service's other flags:

```yaml
services:
  db:
    command:
      - --innodb-buffer-pool-size=${DB_BUFFER_POOL_SIZE:-512M}
      - --innodb-ft-min-token-size=2
```

Add `compose.search.yaml` to `COMPOSE_FILE` in `.env`. Then recreate MySQL and
rebuild the index:

```bash
docker compose up -d db
docker compose exec app php artisan docup:search-index --force
```

The dashboard's **Search** page then shows 2, because it reads the server.

## Choose a search engine

| | MySQL full-text (default) | Meilisearch |
|---|---|---|
| Extra service | None | One |
| Shortest word | 3 characters | 1 character |
| Stopwords | 36 | None |
| Typo tolerance | No | Yes |
| Stemming | No | No |
| Highlighted results | Yes | Yes |
| Recommended | Up to 200,000 sections | Above 200,000 sections |

The threshold was measured. At 200,000 sections, the default engine answered a
search in about 10 ms. A **filtered** search took about 80 ms for 95% of
searches, and every real search is filtered, because DocUp applies access rules
on the server.

At 500,000 sections, the answer depends on the word. On a GitHub-hosted runner,
95% of searches of one project of 10,000 sections finished within:

| The word appears in | Time |
|---|--:|
| Fewer than 1% of sections | 80 ms |
| About 5% of sections | 118 ms |
| Nearly every section | 1.2 s |

So on a very large site, a search for one very common word takes a second or
more on the default engine, and a search across many projects takes several.
Meilisearch has not been measured at this size.

MySQL cannot combine a full-text index with any other index, so it reads either
every section that holds the word, or every section the reader can search.
DocUp chooses the second when the reader's search covers 20,000 sections or
fewer, which is the usual search of one project. A wider search, such as one
across every project a reader can see, reads every section that holds the word,
however few results it asks for.

`docup:doctor` warns when an installation crosses the threshold.

### Give MySQL enough memory

MySQL searches quickly while its tables and search index fit in memory. Once
they do not, it reads the disk for each search. In a test with 500,000 short
sections, a search that took 0.1 s from memory took up to 3 s from disk.

`DB_BUFFER_POOL_SIZE` in `.env` sets how much memory MySQL may use for this. It
ships as `512M`, which suits up to about 100,000 sections. For 500,000 short
sections, the tables and index came to about 1.2 GB, so use `2G`. Longer
sections need more.

To change it, check that the server has that much memory to spare, edit
`.env`, then recreate the database container:

```bash
docker compose up -d db
```

DocUp is unavailable while MySQL restarts, usually for less than a minute.

### How many searches run at once

While the default engine answers a search, MySQL holds every section the
search matches in its memory: about 0.7 KB a section. A search for a word in
nearly every section of 500,000 holds about 360 MB. Fifty such searches at once
used 18 GB in a test, and on a smaller machine MySQL was stopped.

So DocUp runs at most **8** searches at once on the default engine, across the
whole installation. A search that finds no free place is told at once that
search is busy, rather than waiting and keeping a web worker from serving
pages:

- The search box in the reader chrome says **Search is busy. Try again in a
  moment.**
- The search API answers `503` with `"error": "search.busy"` and a
  `Retry-After` header.
- An [AI application](agents.md) is told that search is busy and to try again
  in a few seconds.

Every refusal is counted on `/metrics` as `docup_search_busy_total`, so you
can graph how often it happens and [alert on its rate](monitoring.md). DocUp
also logs a warning, at most once a minute: `Searches are being answered busy:
every place for one was taken (RM-413).` Its `identifier` is `search.busy`.
Now and then, it is a burst passing. All the time, the limit is too low for
your readers, or one reader is searching far more than the others.

To change the number, set `DOCUP_SEARCH_CONCURRENCY` in `.env`, then run
`docker compose up -d`. `docker compose restart` keeps the old value. Allow for the largest search you expect: 8 searches of a word in every
one of 500,000 sections hold about 2.9 GB, while 8 searches over 10,000
sections hold about 56 MB. `0` turns the limit off.

Meilisearch is a service with its own limits, and DocUp does not limit it.

### Switch to Meilisearch

Set these in `.env`, with the address and master key of your Meilisearch
service:

```dotenv
DOCUP_SEARCH_DRIVER=meilisearch
DOCUP_MEILISEARCH_URL=http://meilisearch:7700
DOCUP_MEILISEARCH_KEY=YOUR_MEILISEARCH_MASTER_KEY
DOCUP_MEILISEARCH_INDEX=docup_search
```

Run `docker compose up -d`, then index everything:

```bash
docker compose exec app php artisan docup:search-index
```

The command reads every build again, because the new engine has none of them, so
it takes as long as the first time. Until it has finished, search finds nothing
in the projects it has not reached. The same command does the same when you
switch back, or when Meilisearch has lost its data.

The key never leaves DocUp. DocUp sends every search to Meilisearch itself, and
gives the browser no search token of any kind: a Meilisearch tenant token is a
signed JWT that a browser can read, and that cannot be revoked before it
expires.

!!! warning "Adding a filter later means indexing everything again"

    DocUp declares every attribute it filters on when it first indexes.
    Changing that set makes Meilisearch index everything again, so DocUp would
    treat it as an upgrade step, not an ordinary deployment. If a release ever
    needs a new filter, its release notes will say so, and `docup:search-index`
    will refuse to run until you run it with `--accept-filter-change`, which
    declares the new set and reads every build again.

## What DocUp indexes

DocUp makes one search entry for each **heading**, so a result links to the
section, not to the top of the page.

- **The `default`, `stable` and `latest` versions** of each project. Hidden and
  inactive versions are left out, so a version you hid does not appear in its
  own search results.
- **The content only.** DocUp removes navigation, scripts, stylesheets, and the
  `¶` links generators add to headings. Otherwise a Sphinx sidebar, which
  repeats the whole table of contents on every page, would make every page match
  every search.
- **Your generator's own index, where it has one.** DocUp reads it instead of
  the HTML. Material for MkDocs' `search/search_index.json` is read
  automatically. MkDocs with any other theme writes a file of the same name,
  but it holds plain text with no lists, tables or code blocks, so DocUp reads
  the pages instead.
- **No `404.html`.** It is what a reader sees for an address that does not
  exist, not a page of your documentation.

### Sphinx's JSON output

DocUp reads the output of `sphinx-build -b json` if your build produces it, and
it indexes better than HTML: each page's content comes with no theme around it,
so there is no sidebar to remove.

DocUp does not run that second build for you, because it is a second
`sphinx-build` and its cost is your choice. To produce it, add a step to
`.docup.yaml`:

```yaml
build:
  jobs:
    post_build:
      - sphinx-build -b json docs $DOCUP_OUTPUT/html/_json
```

DocUp looks for `globalcontext.json` under the HTML output, and reads the
`.fjson` pages beside it. The `html` and `dirhtml` builders both work.

### Rank and leave out pages

`search.ranking` and `search.ignore` in `.docup.yaml` work exactly as they do in
`.readthedocs.yaml`, including the parts that surprise people:

```yaml
search:
  ranking:
    api/v1/*: -1
    api/v2/*: 4
  ignore:
    - internal/*
```

- **Ranks run from -10 to 10.** A page at -10 almost never appears. A page at 10
  comes before an equally good match on a page at 0.
- **The last matching pattern wins**, not the most specific one. In the example,
  `api/v2/index.html` ranks 4.
- **`*` matches across `/`**, so `api/*` matches `api/v2/reference/index.html`.
- 🛑 **Setting `ignore` replaces the defaults.** Without it, DocUp leaves out
  `search.html`, `search/index.html`, `404.html` and `404/index.html`, as Read
  the Docs does. Writing `ignore: [internal/*]` makes your 404 page searchable
  again.

Patterns are matched against the file's path in the HTML output, such as
`guide/index.html`, not against its address, such as `/en/latest/guide/`. The
project's **Search** page shows the patterns the indexed builds declared, which
is where to look when a page appears in search and should not.

## When the index is updated

DocUp indexes a project when one of its versions is published, usually within a
minute. The `worker` does it, so it waits for a build that is running. Until it is
done, search answers from the previous index: a page that was there before is found
with its old wording, a page that has gone is left out, and a new page is not
found yet.

DocUp also indexes every project once an hour. That catches everything else, such
as a changed `stable` version or an indexing run that failed.

A project that cannot be indexed does not stop the others. The command names it,
says why, and ends with an error after it has done the rest:

```text
 ERROR  my-docs was not indexed: …
```

Two things are cut to fit the index: a heading longer than 512 characters, and a
heading together with the ones above it longer than 1,024. A page whose path is
longer than 512 characters is left out, and counted as skipped.

🛑 **One exception, deliberately.** When a project's reader policy changes, its
search index is older than its access rules, so DocUp **switches search off** for
that project until the next hourly run, rather than answer from the old
index. An old index would return sections the new policy refuses, and a
disclosure cannot be undone, while an hour without search can. The project's
**Search** page says so, and `docup:doctor` counts the projects affected:

```text
 warn   Search generation gate   3 projects have search DISABLED because
                                 their index predates the current policy.
```

To switch search back on at once, index the project:

```bash
docker compose exec app php artisan docup:search-index --project=my-docs
```

A component shared by several projects is indexed **once**, and searched from
all of them, with each project's own addresses worked out when someone
searches. Sharing a component costs no extra index space or indexing time.

## Reclaim index space

MySQL cannot split a full-text index into partitions, so DocUp removes old
search entries in batches rather than by dropping a partition. That frees
space inside the table, but does not return it to the disk: over 50 publish
cycles, the index grew by about 28%, then stopped growing.

The nightly clean-up reports how much space could be reclaimed:

```text
search_documents: 412.0 MiB data, 980.1 MiB index, 290.4 MiB reclaimable (20.9%)
```

Only `OPTIMIZE TABLE` returns that space, and it **locks** the table while it
rebuilds it, which would stall every search and every publish. So DocUp runs it
only in a maintenance window you set with `DOCUP_MAINTENANCE_WINDOW`, once a
week. [Running DocUp](operations.md#the-maintenance-window) explains the window.
Without one, DocUp never runs it, so run it yourself, at a quiet time:

```bash
docker compose exec app php artisan docup:search-retention --optimize
```

## Search commands

To index every project's `default`, `stable` and `latest` versions:

```bash
docker compose exec app php artisan docup:search-index
```

To index one project, reading every build again rather than reusing what is
already indexed:

```bash
docker compose exec app php artisan docup:search-index --project=my-docs --force
```

To remove orphaned search entries and report the space that could be reclaimed:

```bash
docker compose exec app php artisan docup:search-retention
```

To watch the figures from a monitoring script without removing anything, add
`--report --json`. Without `--report`, every run removes orphaned entries,
including during an indexing pass.

`--force` reads every build of the projects again. Without it, DocUp skips a
build that is already indexed without reading it, which is what makes a shared
component cheap.

## Search syntax

Both engines use the same syntax:

- **Words are combined with AND.** `access token` finds pages with both words.
  The default engine leaves out [words it cannot
  find](#what-the-default-engine-cannot-find). Meilisearch has no such words,
  so it needs every one.
- **The first ten words and phrases count.** Meilisearch ignores any after
  the tenth, so DocUp asks both engines for the first ten only, and both give
  the same results. A word with no letter or number in it, such as `%` or
  `&&`, is left out.
- **A phrase in double quotes is matched exactly.** `"access token"` finds the
  words in that order.
- **Filters narrow a search**: `project:my-docs`, `project:my-docs/v2`,
  `collection:platform` and `self:me`. A version applies to the project it is
  written with: `project:api/v2 project:sdk` searches the API's `v2` and every
  version of the SDK.

Everything else is searched for as text. `OR`, `~`, `*`, a leading `-` and a
trailing `^5` are not operators, so a search never fails with a syntax error. A
reader searching for `C++` gets a search for `C++`. Two results of that:

- **`foo OR bar` does not find pages with only one of them.** `OR` is a word
  like any other. The default engine leaves it out and finds pages with both
  `foo` and `bar`. Meilisearch finds pages with all three words.
- **A leading `-` cannot leave anything out.** That is deliberate: DocUp filters
  results by access on the server, and a minus sign would let a reader subtract
  from a result set the access filter had just defined.

Meilisearch also tolerates typing mistakes, and treats the last word of a
search as a prefix, with no syntax needed. DocUp has no operator for either,
because the default engine has neither, and one syntax that works everywhere is
worth more than two that differ.

## Search across a collection

`collection:platform` searches every project in that collection that the reader
can read:

- **A collection decides where a search looks, not what a reader can read.**
  DocUp checks each version inside it, one at a time, with the same decision as
  opening the page. Adding projects to a collection can never let anyone read
  more.
- **Results name their project, and link to it.** A result from another project
  is a complete address on that project's own host and path.

One search looks at **64 mounts** at most. The project the reader is on is
always one of them, the rest come from the collection in order, and DocUp leaves
out the rest. There is no setting: each mount costs DocUp an access decision for
each version, and a search must answer within 200 ms for 95% of searches. A
collection with more than 64 mounts on one host is large enough that
[Meilisearch](#choose-a-search-engine) is the right answer anyway.

## The search API

Scripts search through the dashboard's host, not the documentation host:

```bash
curl -s "https://docs-admin.example.com/api/v3/projects/$PROJECT/search?q=access+token&limit=10" -H "Authorization: Bearer $DOCUP_TOKEN"
```

The token needs the `project.view` capability, and the person who created it
needs a role that gives `project.view` **on that project**. So taking away
someone's role closes their tokens too, without anyone having to find and revoke
them.

The response looks like this:

```json
{
  "query": "access token",
  "version": 1,
  "project": "my-docs",
  "results": [
    {
      "title": "Rotating tokens",
      "href": "/en/v2/security/#rotating-tokens",
      "project": "my-docs",
      "version": "v2",
      "page": "Security",
      "section": "Rotating tokens",
      "excerpt": "An access token is rotated without downtime by …",
      "highlight": [
        { "text": "An ", "mark": false },
        { "text": "access token", "mark": true },
        { "text": " is rotated without downtime by …", "mark": false }
      ],
      "title_highlight": [{ "text": "Rotating tokens", "mark": false }]
    }
  ]
}
```

`limit` is 10 by default, and at most 50. `version` is the version of the
response's format, not of the documentation: each result names its
documentation version.

### Highlighting is a list of pieces

`highlight` and `title_highlight` are lists of `{text, mark}` pairs. Join them in
order, and emphasise the pieces where `mark` is `true`.

They are not HTML, and not character positions, on purpose. HTML in a field
called `excerpt` leaves every program that shows it to escape it correctly. A
character position is wrong the first time a page contains an emoji, because
PHP and JavaScript count characters differently.

### What the API returns

- **A token reads as a member.** It reads public and members-only versions, and
  nothing above that. It never returns a `restricted` version, and a token can
  never stand in for membership of a group at your identity provider.
- **A project in another organisation is a 404**, exactly like a project that
  does not exist. The two answers are identical, because answers that differed
  would tell a stranger which of your projects exist.
- **A project that no host serves returns an empty list**, because a result
  would have no address to link to.
- **Answers are never cached by a shared cache**, because they depend on the
  token.

### Rate limits

Readers' searches and the API are limited in two different ways.

- **Readers' searches**: beyond **60 requests a minute** from one source, the
  next request gets `429` with a `Retry-After` header. The wait starts at 60
  seconds and doubles for each repeat, up to an hour, and DocUp remembers a
  source for 24 hours, so a scraper that returns every hour does not get a new
  allowance each time.
- **The API**: **120 requests a minute** for each token, 30 a minute for a
  request with no token, and 600 a minute from one address whatever the
  token. A request over a limit gets `429` with a `Retry-After` header, and the
  allowance returns the next minute: the wait does not double.

Keep a large job under the limit, rather than retrying through it: each retry
lengthens the wait.

A `503` with `"error": "search.busy"` is different: the installation was
running as many searches as it allows. Nothing is wrong with the request, and
repeating it after `Retry-After` seconds works. See
[How many searches run at once](#how-many-searches-run-at-once).

## Next steps

- [Reader chrome](addons.md#search): how the search box in the chrome takes
  over your generator's search.
- [Composition modes](composition.md): how components shared between
  projects are built and served.
- [Running DocUp](operations.md#the-maintenance-window): set a maintenance
  window for reclaiming index space.
