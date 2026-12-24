# Redirects, 404 pages and crawlers

A documentation address that someone linked to is a promise. This page shows
how to keep that promise after you reorganise, what DocUp does when no rule
applies, and what DocUp tells search engines and AI agents.

## How DocUp answers a request

DocUp handles every request in the same eleven steps, always in this order:

1. ACME certificate challenges, at `/.well-known/acme-challenge/`
2. HTTP to HTTPS
3. The canonical hostname
4. Path normalisation
5. Which project and mount the address belongs to
6. Which version and page it names
7. Whether the reader may read it
8. Your **forced** redirect rules
9. Redirects that DocUp creates for itself, such as for a moved mount
10. Whether the page exists
11. Your **unforced** redirect rules, in order

Steps 8 and 11 are both your rules. The difference between them is step 10:

- **A forced rule** applies even when the address names a page that still
  exists. Use one to retire a page your generator still produces.
- **An unforced rule** applies only when the address names nothing. Use one to
  catch links to pages you removed.

If you are not sure, leave a rule unforced. A forced rule whose pattern is
wider than you meant hides a page that works.

## Add a redirect rule

Redirect rules are managed through the API, with a token that has
`project.update`. This rule sends one moved page to its new address:

```bash
curl -s -X POST https://docup.example.com/api/v3/projects/$PROJECT/redirects \
  -H "Authorization: Bearer $DOCUP_TOKEN" -H 'Content-Type: application/json' \
  -d '{"kind":"exact","from":"/en/v2/old.html","to":"/en/v2/new.html"}'
```

The request takes these fields:

- **`kind`**: the rule type, from [the table of rule types](#rule-types).
- **`from`** and **`to`**: the pattern and the target. A `clean_url` or
  `html_extension` rule takes no `to`, because DocUp works the target out.
- **`status`**: `301`, `302`, `307` or `308`. The default is `301`.
- **`forced`**: `true` for a forced rule. The default is `false`.
- **`position`**: where the rule sits among the project's rules. Rules are
  checked in order.

`GET /api/v3/projects/$PROJECT/redirects` lists a project's rules. To change a
rule's pattern, delete it with `DELETE /api/v3/projects/$PROJECT/redirects/$RULE`
and add it again: DocUp checks the whole rule set for loops each time you add
one.

## Rule types

| Type | Use it when | Pattern | Target |
|---|---|---|---|
| `exact` | One page moved | `/en/v2/old.html` | `/en/v2/new.html` |
| `prefix` | A section moved | `/en/v2/guide/:splat` | `/en/v2/handbook/:splat` |
| `version_agnostic` | A page moved in every version | `/api/old.html` | `/reference/new.html` |
| `clean_url` | You switched to addresses without `.html` | A scope, such as `/en/v2/` | Worked out by DocUp |
| `html_extension` | You switched back to `.html` addresses | A scope | Worked out by DocUp |
| `regex` | Nothing else fits | A PCRE pattern | A target with `$1`-style references |

When a page moves, reach for `version_agnostic` first. Its pattern leaves out
the language and the version, and DocUp fills in whatever the request had. One
rule covers every version you have now and every version you add later.

Three more rules apply to every type:

- **Write patterns from the project's own address.** Write
  `/en/v2/guide/install.html`, not `/docs/handbook/en/v2/guide/install.html`.
  Your rules then keep working if the project moves.
- **Use `307` or `308` for an API endpoint.** They keep the request's method
  and body, where `301` and `302` allow a client to turn a POST into a GET.
- **A target must be on this site, or on a domain your organisation has
  verified.** Write a path that starts with `/`, or a full address on a
  verified domain. DocUp refuses any other target, because a redirect to a
  host you do not control would be an open redirect on a domain your readers
  trust.
- **DocUp checks the target again once `:splat` or `$1` is filled in.** A rule
  such as `/blog(/.*)` to `/$1` would turn `/blog/evil.example/login` into
  `//evil.example/login`, which a browser reads as another site. A rule whose
  filled-in target would leave your site, or would have an empty segment
  (`//`), does not fire, and the request is answered as if no rule matched.
- **A `version_agnostic` rule may send every version to one full address**
  on a verified domain, such as `https://handbook.example.com/api.html`. DocUp
  sends it as written, without the version in front.

## Why a rule is refused

DocUp checks a rule when you add it:

| Refusal | Why |
|---|---|
| `redirect.cycle_detected` | Your rules would form a loop. |
| `redirect.self_redirect` | The pattern and the target are the same path. |
| `redirect.splat_missing` | A `prefix` pattern does not end in `:splat`, or a `:splat` pattern's target drops `:splat`, so a whole section would go to one page. |
| `redirect.target_not_proven` | The target is on a domain your organisation has not verified. |
| `redirect.status_refused` | The status is not `301`, `302`, `307` or `308`. |
| `redirect.regex_nested_quantifier` | The pattern has a nested quantifier, such as `(a+)+`, which can take exponential time. |
| `redirect.regex_too_long` | The pattern is over 255 bytes. |

The loop check works on the paths you wrote. It cannot see a loop that a
`prefix` rule makes by pointing inside its own pattern, so DocUp also follows
at most four redirects for one request. A longer chain answers with a 404
page rather than looping.

## Spaces and accents

Write an address as it reads: a rule from `/café/` also matches a browser asking
for `/caf%C3%A9/`. A `regex` rule is the exception. It is compared with the
address as the browser sends it, so write `caf%C3%A9` in its pattern.

## Regular expressions are limited

Six limits apply to `regex` rules:

- A pattern is at most 255 bytes.
- A pattern with a nested quantifier is refused before it ever runs.
- The pattern must compile.
- PCRE gets a lower backtracking budget than usual.
- DocUp checks at most **20** regex rules for one request.
- The operator can turn regex rules off for the whole installation, with
  `DOCUP_REDIRECT_REGEX=false`.

The limit of 20 is a fixed count, not a time limit, so a rule behaves the
same on a quiet morning and under heavy load.

Patterns must match the whole path: `/guide/.*` does not match
`/not-the-guide/page.html`. That holds for every branch of an alternation too:
`/old|/legacy` matches `/old` and `/legacy` and nothing longer. Write `\~` or
`~` for a tilde; both work.

## Twelve worked cases

A test checks each of these cases against the rules below, and this table is
generated from the same cases, so the two cannot disagree.

The rules, in order, are:

1. A forced `exact` rule.
2. A `prefix` rule.
3. A `version_agnostic` rule.
4. A `clean_url` rule.
5. An `exact` rule with status 307.
6. A `regex` rule.
7. An `exact` rule with status 308.
8. The first of a chain of two `exact` rules.
9. The second rule of that chain.

<!-- BEGIN GENERATED: url-cases -->

| # | Case | Request | Status | `Location` | Rule | Why |
|---|---|---|---|---|---|---|
| 1 | Forced | `/en/v2/retired.html` | 301 | `/en/v2/replacement.html` | `exact#1` | A forced rule fires before the existence probe, so it retires a page the generator still emits. |
| 2 | Prefix | `/en/v2/guide/install.html` | 301 | `/en/v2/handbook/install.html` | `prefix#2` | The remainder after the prefix is substituted for `:splat`. |
| 3 | Prefix | `/en/v2/guide/` | 301 | `/en/v2/handbook/` | `prefix#2` | An empty remainder still matches: a section that moved moved its index too. |
| 4 | Version-agnostic | `/en/v2/api/old.html` | 301 | `/en/v2/reference/new.html` | `version_agnostic#3` | The rule names neither language nor version; the engine re-attaches what the request carried. |
| 5 | Version-agnostic | `/ja/v9/api/old.html` | 301 | `/ja/v9/reference/new.html` | `version_agnostic#3` | The same single rule covers a language and a version that did not exist when it was written. |
| 6 | Clean URL | `/en/v2/tutorials/first.html` | 301 | `/en/v2/tutorials/first/` | `clean_url#4` | The target is computed, not written; the rule supplies only the scope. |
| 7 | Clean URL | `/en/v2/tutorials/index.html` | 301 | `/en/v2/tutorials/` | `clean_url#4` | An index becomes its directory, not `…/index/`. Getting this wrong 404s every section root. |
| 8 | Status 307 | `/en/v2/hooks/receive` | 307 | `/en/v2/webhooks/receive` | `exact#5` | Method and body preserved. Read the Docs has only 301/302 and cannot express this. |
| 9 | Status 308 | `/en/v2/upload` | 308 | `/en/v2/uploads/` | `exact#7` | Permanent and method-preserving: the pair 301 cannot give. |
| 10 | Regex | `/en/v2/rfc-42.html` | 302 | `/en/v2/proposals/42/` | `regex#6` | A back-reference in the target. Contained by all six limits on regular expressions. |
| 11 | Chain | `/en/v2/a.html` | 301 | `/en/v2/c.html` | `exact#9` | Two hops followed server-side, so the reader gets one redirect rather than two round trips. |
| 12 | Absence | `/en/v2/never-existed.html` | 404 | — | — | No rule matches, so the 404 chain answers. A rule set is not a catch-all. |

<!-- END GENERATED: url-cases -->

## When nothing matches

When no page and no rule matches, DocUp tries these in order:

1. `{path}/index.html`, with a 302 redirect to the address with a slash
2. Your redirect rules, in order
3. The `404.html` page of the mount the address belongs to
4. The primary mount's `404.html`
5. The default version's `404.html`, when that version and the project are
   both public
6. DocUp's own 404 page

A target may end in a `#fragment`, such as `/en/v2/guide.html#install`.
DocUp keeps it, and the browser goes to that heading.

### Why your `404.html` is sometimes skipped

A 404 page can be served at any depth of address, so generators write it with
addresses that start at the root, such as `/css/main.css`. MkDocs Material's
404 page has eight of them.

Those addresses are right only when your pages are served from the root of
the host. Under `/en/latest/` or `/docs/`, `/css/main.css` is not your
stylesheet. DocUp notes whether your `404.html` uses root addresses when it
receives the build, and uses such a page only for a `single_version` project at
the root of its host, with no prefix and no mount path. Anywhere else it shows
its own page, rather than show yours without its styles.

To use your own 404 page under a language and version, or under a path, build
it with no root addresses.

### 404 pages are cached, and bursts are limited

A shared cache at the edge can keep a 404 page for a short time when the page
really does not exist. DocUp never lets a cache keep a 404 page that stands in
for something private.

A source that causes more than 60 404 pages in a minute is held off for a
minute. More 404 pages while it is held off do not lengthen it. If the source
does it again after the minute is over, it is held off for two minutes, then
four, up to an hour. DocUp forgets the count after a day. Readers with a few
stale bookmarks are never affected.

## Files for crawlers and agents

DocUp writes four files for each domain a project is served on, and writes
them again when you publish, and when who can read the project changes:

| File | What it is |
|---|---|
| `robots.txt` | The crawl rules, with a `Sitemap:` line |
| `sitemap.xml` | Every listed, published, public version and page, with `hreflang` |
| `llms.txt` | An index of the project's menu, for AI agents |
| `llms-full.txt` | The same index, followed by the text of each page as Markdown, up to 10 MiB |

Five rules decide what these files say:

- **A project that nobody can read without signing in has none of them.** All
  four answer with the 404 page its other addresses give, because a file with
  the project's name in it would tell a stranger that the project exists. The
  files appear when one published version is public.

- **A file your build ships wins.** If your generator produces a `robots.txt`,
  DocUp serves it and never uses its own.
- **Only the project's main domain can be indexed.** Every other verified
  domain serves the same pages with `Disallow: /` and
  `X-Robots-Tag: noindex`, so that a search engine indexes the pages once.
- **Hidden versions are left out of the sitemap.** A version that is hidden
  from lists still answers at its own address, and a sitemap that listed it
  would undo the point of hiding it.
- **A file written before an access change is never served.** The files list
  what an anonymous visitor can read, so a file written before a project was
  made private would list pages nobody can now read. Until DocUp has written
  the files again, `sitemap.xml`, `llms.txt` and `llms-full.txt` answer with a
  404 page, and `robots.txt` serves default rules with no `Sitemap:` line. If
  writing them fails, they stay that way until the next publish, or until you
  run `php artisan docup:generated-files`.

!!! warning "Never put a robots.txt file in public/"

    🛑 The web server serves a file in the application's `public/` directory
    before DocUp runs. One `robots.txt` there would answer for every host of
    the installation, and replace the file DocUp works out for each host:
    the only one that knows whether a host is a project's main domain, a
    second domain or a preview. A test fails DocUp's own build if
    `robots.txt`, `sitemap.xml`, `llms.txt` or `llms-full.txt` appears in
    `public/`. To change a project's crawl rules, ship the file from your
    build.

### Markdown copies of your pages

Every page has a Markdown copy, for people and agents that want its text
without its design. Put `/_/md/` straight after the domain:

```text
https://handbook.example.com/_/md/en/latest/install.html
```

DocUp makes the copy when you publish, not when a request arrives, so it always
belongs to the same build as the page. The same access rules apply to both.

If your generator writes Markdown files of its own beside the HTML, DocUp
serves those at their own addresses, unchanged.

To let AI assistants search your documentation, including the private parts a
person may read, see [Let AI agents read your documentation](agents.md).

## Next steps

- [The public project index](project-index.md): the list of public projects
  at the root of the documentation apex.
- [Composition modes](composition.md): how mounts decide which build answers
  an address.
- [Monitoring](monitoring.md): the 404 and penalty metrics to alert on.
