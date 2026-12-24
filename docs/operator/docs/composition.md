# Composition modes

One DocUp project can serve documentation from several repositories as one
site. This page explains how DocUp combines them, the two ways it can, and
what happens when two repositories collide.

## Components and mounts

Each repository's part of a project is a **component**. A component belongs
to your organisation rather than to a repository, so if the code moves to
another repository, you change one setting and no address changes.

A version of the project **mounts** each component at a path. Three
repositories mounted at the root, at `author` and at `reference` serve as one
manual, and a reader never learns there were three.

## The two modes

DocUp can combine components in two ways:

- **`mount`**, the default, combines them when they are served. Each component
  builds on its own, and DocUp sends each address to the build that made it.
  A push builds the component it changed. **Build now** and a schedule build
  every component that has a repository, each as a build of its own.
- **`single_pass`** combines them when they are built. DocUp checks out every
  repository side by side in one sandbox, and one generator run builds the
  whole site.

`single_pass` exists for Antora, where a site is a playbook over several
content sources, and building them apart would lose the cross-source features
you chose Antora for. For every other generator, use `mount`.

Every project starts in `mount`. To change it, open the project's
**Overview** page and choose under **How the sources are put together**, or
send `merge_policy` to `PATCH /api/v3/projects/{project}`. You need to be
able to change the project's settings. The new mode applies from each
version's next build; what is published now does not change.

!!! note "The modes behave differently, not only build differently"

    The two modes differ in where the menu comes from, what happens when one
    repository's build fails, and whether a broken link between repositories
    stops a build. Read the table before you change a live project's mode.

## How the two modes compare

<!-- BEGIN GENERATED: mode-matrix -->

| Behaviour | `mount` (default, serve-time) | `single_pass` (opt-in, build-time) |
|---|---|---|
| **Navigation source** | Per-component nav fragments, spliced into the project version's layout tree with each mount's prefix applied to every href. | The one generator's own navigation for the whole site. There is one build, so there is one nav and nothing to splice. |
| **Search document provenance** | Each document belongs to the component whose build produced it, so a result can name the contributing repository and commit. | Documents belong to the composed build. The contributing source is recoverable only from the path, because one build produced them all. |
| **404 chain** | Longest-prefix mount match, then that build's file manifest, then the primary mount's 404.html. A miss inside one mount never falls through to another mount's content. | One file manifest for the whole version, so the 404 chain has one step and the 404.html is the composed build's. |
| **Cross-reference mechanism** | Serve-time 302 through /_/x/{component_key}/{path} against the published manifest, with objects.inv served directly. | Resolved inside the build by the generator's own mechanism — Antora xref, real intersphinx — so no redirect is involved. |
| **Offline-format emission** | Primary mount only. A non-primary mount's pdf, epub or htmlzip is not served. | The composed build's, covering every source at once, which is the one thing single_pass gives that mount cannot. |
| **Provenance record** | One provenance.json per component build, and the version manifest names which build served which mount. | One provenance.json naming every contributing source and commit, because one container saw them all. |
| **One contributor build failing** | The live composition keeps serving: the failed build is not a selector candidate, so the mount resolves to its previous success. | The whole publication fails. One sandbox, one exit code — which is the cost of the shared namespace single_pass exists for. |
| **Fragment cacheability** | Cacheable per source, and shareable between projects when base_url_mode is relative. | Not cacheable per source: the output of one source depends on the others, which is what the shared pass is for. |

<!-- END GENERATED: mode-matrix -->

## The first build of a site with several components

A site is published whole. While a component that the site requires has no build,
the others are built, kept and not published, and their build logs say:

```
publish: ok
succeeded, but not published yet: another component of this site has no build; it is published with that one
```

The last build publishes the whole site. If it fails, correct it and build
again. The builds that succeeded are used as they are.

If the components cannot be published together, because two of them write the
same path for example, the build fails with `conflict.composition_refused`. The
line above it in the build log names the components and the path.

## When a component is built once, and when it is not

A component that several projects mount is built once, and every project serves
that build. This works because most generators write relative links, which are
right wherever the pages are mounted. `base_url_mode: relative` means that.

`base_url_mode: injected` tells the build the path it will be served from, as
`$DOCUP_BASE_PATH`. The build then works at that path only, so DocUp makes one
for each path. Projects that serve the component at the same path, each on its
own host, still share a build.

Docusaurus, VitePress and Starlight always write the path into their pages, so
DocUp treats them as `injected` whatever the setting says. Four things follow:

- **A project moved to another path needs a new build, and DocUp starts it.**
  When a version is renamed or a domain mount moves, DocUp builds each version
  whose served build was made for another address, if building is on and the
  version builds from a repository. The build is recorded as `manual`, asked
  for by whoever renamed the version, or by DocUp itself after a domain
  change. Until it is published, the pages have no
  styles. An uploaded site has to be uploaded again, built for the new address.
- **A renamed version works, at its old address, until then.** DocUp redirects
  the old address, and the pages go on using it until the new build.
- **A project served at two paths works at one of them.** The build is made for
  the canonical address.
- **A preview builds only the components its pull request changes.** Another
  component made with one of these generators has no styles in a preview.

## Generators that `single_pass` supports

`single_pass` refuses a generator it cannot combine safely, rather than
quietly using `mount` instead. A silent fallback would give the project a
different 404 page, different cross-references and a different way to fail
from the mode you chose.

<!-- BEGIN GENERATED: single-pass-precedence -->

| Preset | `single_pass` | What happens to the repository's own configuration |
|---|---|---|
| `antora` | **supported** | DocUp writes the playbook into `/workspace/composition` and points Antora at it with no `--fetch`. A repository's own `antora-playbook.yml` stays on disk and is **never read**, so it can neither add a source nor redirect one. Each source's own `antora.yml` is still authoritative for its component name, version and nav — that is the source's own content, not the site's shape. |
| `mkdocs` | refused | Not supported. `mkdocs-monorepo-plugin` composes through `!include`, which reads a path out of the included file — so a contributing repository would be able to name a fourth source from inside its own `mkdocs.yml`, and only the project may choose its sources. Composing MkDocs safely means DocUp generating a file per source and discarding each repository's own, and that is a different feature from including theirs. |
| `sphinx` | refused | Not supported. `sphinx-multiproject` selects **one** docset per build through a `PROJECT` environment variable: it builds many docsets from one repository, not one site from many repositories. Sphinx's answer to this shape is intersphinx, which is `mount` mode and its cross-references. |
| `mdbook` | refused | Not supported. mdBook has one `SUMMARY.md` and one source root by design. |
| `docusaurus` | refused | Not supported. Multi-instance plugins compose docsets inside one repository, not across checkouts, and the configuration that would do it is the repository's own JavaScript. |
| `vitepress` | refused | Not supported, for the same reason as Docusaurus: the configuration is executable and is the repository's. |
| `starlight` | refused | Not supported, for the same reason as Docusaurus. |

<!-- END GENERATED: single-pass-precedence -->

## When two repositories collide

If two components both produce the same address, such as `index.html` at the
same path, the build fails. The error names both repositories and the exact
path. Otherwise, which repository won would depend on which build finished
last.

DocUp also refuses a new mount whose path sits inside an existing one, such
as `api` and `api/v2`, unless you override it explicitly. The override is
recorded in the audit log, and DocUp adds redirects so that the addresses the
new mount hides keep working.

## See which commit is served

`/_/composition`, on the documentation host, shows which commit of which
repository produced each published version. For each component, it lists the
branch or tag, the commit, the build and when the build ran. An auditor can
read it without access to the dashboard.

It lists only what the reader is allowed to read. DocUp leaves out each
component and version the reader could not open. A reader who can read
nothing on the host gets what a page would give them: a sign-in prompt or a
404 page. Each version names its project and the path it is mounted at,
because one host can serve more than one project.

It lists at most 100 versions, newest first. When a host serves more than one
project, each project's newest versions are listed in turn, so no project is
left out. When versions were left out, the document says
`"truncated": true`.

## Next steps

- [Connect repositories](repositories.md): connect the repositories a
  project is made from.
- [Redirects, 404 pages and crawlers](redirects.md): how DocUp answers an
  address that a mount does not cover.
- [Publish your first project](first-project.md#build-from-a-repository-instead):
  the API calls that mount a component in a version.
