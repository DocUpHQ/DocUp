# DocUp

DocUp serves every version of your documentation on your own domains, public
or behind your organisation's sign-in. You upload the site your CI builds, or
let DocUp build it from git. DocUp is open source under Apache-2.0, with no
paid tier and no licence key.

## Get started

- **[Install DocUp](operator/docs/installing.md)**: run DocUp on your own
  server with Docker Compose. A trial on one machine takes about 15 minutes.
- **[Publish your first project](operator/docs/first-project.md)**: create a
  project, upload a built site and read it in a browser.
- **[Migrate to and from DocUp](operator/docs/migrating.md)**: bring projects
  over from Read the Docs, or move them between DocUp installations.

## Run DocUp

For the person who installs DocUp and keeps it running.

- [Operating DocUp](operator/docs/index.md): what an operator looks after,
  and which page covers each task.
- [Who can read your documentation](operator/docs/access.md): make a project
  public, private, or readable by some people only.
- [TLS and certificates](operator/docs/tls.md): serve documentation over HTTPS
  on your own domains.
- [Back up and restore](operator/docs/backup.md): protect an installation and
  bring it back.
- [Upgrade DocUp](operator/docs/upgrading.md): move to a new release safely.

## Write documentation

For the person who writes documentation in a repository and publishes it.

- [Writing for DocUp](author/docs/index.md): describe your build in
  `.docup.yaml` and choose a toolchain.
- [Builds](author/docs/builds.md): what happens during a build, and what a
  build can reach.
- [Navigation](author/docs/navigation.md): how your repository's menu becomes
  part of the project's site.
- [What DocUp will accept](author/docs/uploads.md): the size limits and file
  rules for an uploaded site.

## Reference

- [The `.docup.yaml` reference](reference/docs/index.md): every key a
  repository's configuration file accepts.
- [Configuration reference](operator/docs/configuration.md): every setting in
  the installation's `.env` file.
- [Command line](operator/docs/cli.md): every `docup:` command an operator can
  run.
