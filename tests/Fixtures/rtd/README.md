# A captured Read the Docs project

What `docup:import:rtd --capture=<dir>` reads, and what `tests/Feature/Portability`
drives §17 Phase 34's exit criterion against.

🛑 **Hand-written to the shapes verified against `docs.readthedocs.com` on
2026-12-07, not captured from a live account.** The project, its subproject and
its translation are fictitious, and there is no token here: the importer reads
`DOCUP_RTD_TOKEN` from the environment and has no `--token` option precisely so
a credential cannot end up in a file like this one.

The names are `<slug>.<resource>.json`, which is the layout `--capture` reads:

| File | Read the Docs endpoint |
|---|---|
| `acme-sdk.project.json` | `GET /api/v3/projects/acme-sdk/` |
| `acme-sdk.versions.json` | `GET /api/v3/projects/acme-sdk/versions/` |
| `acme-sdk.redirects.json` | `GET /api/v3/projects/acme-sdk/redirects/` |
| `acme-sdk.subprojects.json` | `GET /api/v3/projects/acme-sdk/subprojects/` |
| `acme-sdk.translations.json` | `GET /api/v3/projects/acme-sdk/translations/` |

The subproject, translation and reserved-alias children have their own files
under their own slugs (`acme-cli.*`, `acme-sdk-fr.*`, `acme-page.*`), because
the importer fetches each one's versions separately.

Two things in here are deliberately awkward, because the exit criterion is only
worth anything if the fixture contains what a real migration contains:

- `acme-sdk.redirects.json` holds one of every redirect type Read the Docs
  documents but one, including `html_to_clean_url`, whose name inverts on the
  way across (it is DocUp's `clean_url`), a wildcard `page` redirect, and
  one `sphinx_html` type that Read the Docs does not document and the importer
  must therefore report rather than guess at. The one left out,
  `clean_url_to_html` (DocUp's `html_extension`), is in
  `acme-cli.redirects.json`, because the two inverse rules in one project
  would send a reader round in a loop.
  Redirect 7305 (`/faq.html`) is switched off, as a team turns one off on
  Read the Docs, and must arrive switched off (RM-674).
- `acme-sdk.subprojects.json` holds a subproject aliased **`page`**, which Read
  the Docs allows and §8.2.6 reserves. That is §8.21.2's "not expressible as a
  domain-mount prefix" case, and the importer has to keep the URL by generating
  a 301 rather than reporting it and moving on.
- `acme-sdk.versions.json` holds a `type: "external"` version — a pull-request
  build, which §8.20 models as a preview and `VersionOperations::create()`
  refuses outright — so the import has to exclude it without reporting 300
  findings for a project with 300 open pull requests.
