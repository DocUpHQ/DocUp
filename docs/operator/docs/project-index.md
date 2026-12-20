# The public project index

The **project index** is the page at the root of your documentation apex. It
lists the projects that anyone can read, so a visitor who types the bare
domain finds something useful. This page explains what the index shows, why a
project might be missing from it, and what it deliberately leaves out.

## What anyone can see at the apex

Three addresses on the documentation apex answer to anyone, before any
project is involved:

| Address | What it is |
|---|---|
| `https://docs.example.com/` | The project index |
| `https://docs.example.com/robots.txt` | The index's own crawl rules, which point crawlers at the sitemap |
| `https://docs.example.com/sitemap.xml` | One address per public project |

Signed-out visitors to the dashboard's root, such as
`https://docup.example.com/`, see the same index rather than a bare sign-in
form. That copy is marked `noindex` and names the documentation apex as its
canonical address, so search engines index the page once.

## Which projects are listed

The index lists a project only when all four of these are true:

1. The project's visibility is `public`.
2. The project is not deleted.
3. The project has at least one published version that is itself `public`.
4. The project's main address is on a domain that DocUp can serve.

A project that fails any of the four is left out, with no placeholder and no
explanation.

## If a project you expect is missing

Check the third and fourth conditions first. They catch more installations
than the other two:

- **Nothing public is published yet.** A public project whose versions are
  all private, or that has never published, has nothing to link to. Open the
  project's **Versions** page in the dashboard, and check that at least one
  published version is public.
- **The project's domain is still waiting for DNS.** A project whose main
  address is a custom domain is not listed until DocUp has verified that
  domain. Open the project's **Domains** page, and check the state of its main
  address.

The index leaves these projects out because it is a list of links, and a link
that leads to a 404 page is worse than no link.

## What the index never tells a visitor

The index shows no total, no "showing 3 of 11", no pagination, and no
message that tells "nothing is public" apart from "nothing exists". A count
would tell a stranger how many private projects you have, which is the fact
the index exists to keep private.

For the same reason, the list does not grow when one of your own people
signs in. It is the installation's statement of what is public, not a
personal list. Each person's own projects are on the dashboard's
**Projects** page.

## Branding

The index uses your installation's branding: its name, logo, favicon and theme.
It reads them the same way the sign-in pages do, and that way has no means of
naming a single project. A project's own logo cannot appear on the index, even
by mistake.

[Branding and themes](branding.md) covers how to set installation branding.

## If you do not want an index

Set every project to a visibility other than `public`. The index then shows
its empty state, which says nothing about why it is empty.

There is no setting that turns the index off. The apex has to answer
`robots.txt` for crawlers, and a 404 page beside a working `robots.txt` would
look broken. Do not place a `robots.txt` file of your own in the application's
`public/` directory either:
[Redirects, 404 pages and crawlers](redirects.md#files-for-crawlers-and-agents)
explains why.

## Next steps

- [Who can read your documentation](access.md): set a project's visibility,
  and the visibility of each version.
- [Domains and certificates](tls.md): verify a custom domain, so a project that
  uses it can be listed.
- [Redirects, 404 pages and crawlers](redirects.md): control what crawlers see
  on each project's own domain.
