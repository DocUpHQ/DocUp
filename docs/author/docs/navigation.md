# Navigation

In a project built from one repository, your generator's own navigation is
the site's navigation, and there is nothing to set up. This page is about
projects built from several repositories, which DocUp calls **composed**
projects. Each repository's part of a composed project is a **component**,
and each component has a short name, such as `glossary`.

A composed project's navigation has two layers. Each repository decides the
order of its own pages, and the project decides where each repository's pages
appear. Neither layer can do the other's job.

## Your repository's navigation fragment

Each build produces a **navigation fragment**: a tree of your repository's
pages, with each link written relative to your repository's own root. DocUp
takes it from the `nav:` key of your `.docup.yaml` if you wrote one, and from
your generator's own output if you did not.

```yaml
nav:
  - Getting started: index.html
  - Guides:
      - Authentication: guides/auth.html
      - Webhooks: guides/webhooks.html
```

The project adds the address it gives your repository to every link. A
project that places your repository at `reference` turns `index.html` into
`/reference/index.html`. Another project can place the same repository
somewhere else, and the same fragment is still correct.

🛑 Write every link relative to your repository's root. DocUp drops a link
that starts with `/` or with a scheme such as `https:`, because it cannot
place that link inside the project.

## The project's layout tree

The project holds a **layout tree**: its own menu, with an `include`
placeholder where each repository's fragment goes.

```yaml
- Introduction: index.html
- Using it:
    - {include: author}
- Reference:
    - {include: reference}
```

So a project made from three repositories can arrange its menu by topic. A
reader sees "Using it" and "Reference", not "repository one" and "repository
two".

If a required `include` cannot be filled, the project does not publish. That
way, readers never see a site with a section missing.

## Single-pass projects have one layer

A project in `single_pass` mode builds every repository together in one build,
so its menu is the generator's own, made by that build. The layout tree does
not apply, so a `single_pass` project cannot arrange its menu by topic the way
a `mount` project can. *Composition modes*, in the operator guide, compares
the two modes.

## Link to another repository's pages

To link to a page in another component of the same project, start the link
with `/_/x/` and the other component's short name:

```markdown
See the [glossary](/_/x/glossary/terms.html).
```

DocUp finds where that repository is placed now and redirects the reader
there. If a project moves the repository, every link to it follows, and the
repository that wrote the link does not need building again.

A link that DocUp cannot resolve is recorded as a link issue on the
published version. It does not fail your build, or the build of the other
repository: one broken link must not stop a whole manual publishing.

Sphinx's intersphinx works without redirects: DocUp serves each component's
`objects.inv` file directly, at a fixed address.

## Next steps

- [Builds](builds.md): how your repository's build runs.
- [What DocUp will accept](uploads.md): the limits every build must meet.
