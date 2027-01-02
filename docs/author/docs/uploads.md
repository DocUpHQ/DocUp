# What DocUp will accept

DocUp checks every build and every upload when it arrives, before it stores
anything. This page lists the formats, the size limits and the rules, with
the identifier of each refusal, so you can find this page from a failed
upload.

The limits apply to every project on the installation. Only the operator can
change them, as [Raise a limit](#raise-a-limit) describes.

## Upload from your CI

To publish a site your own pipeline built, upload it as an archive to a
version of your project.

You need an API token that can publish. Create one on your organisation's
**API tokens** page in the dashboard: select **Create a token**, choose
`project.version.publish` under **What it may do**, limit **Where it works**
to your project, then select **Create token**. Copy the secret: DocUp shows it
once.

Then, in your pipeline, upload the archive:

```bash
PROJECT=handbook
VERSION=latest
curl -s -X POST https://docs-admin.example.com/api/v3/projects/$PROJECT/versions/$VERSION/uploads -H "Authorization: Bearer $DOCUP_TOKEN" -F archive=@site.tar.gz
```

Replace `docs-admin.example.com` with your dashboard's hostname. Keep the
token in your CI's secret store as `DOCUP_TOKEN`, never in the repository.

An upload to a channel version, such as `latest`, is published straight
away. The dashboard's **Versions** page can upload the same archive by hand:
select **Upload** in the version's row.

### Roll a version back

If a publish went wrong, put the version back as it was before it:

1. On the project's **Versions** page, open the version's actions menu and
   select **Roll back**.
2. Optionally, enter a **Reason**. It is shown beside the pin.
3. Select **Roll back**.

Readers see the earlier pages at once. The row shows **Pinned**, with the
reason. You need the `project.version.rollback` capability, which project
maintainers and administrators have. Through the API, it is
`POST /api/v3/projects/{project}/versions/{version}/rollback` with an optional
`reason`. DocUp refuses a rollback when no earlier published state's files are
still kept.

### Upload to a version that was rolled back

A rollback **pins** the version, so that the next push does not publish the bad
release again. DocUp still stores each upload from a pipeline, and answers
`202` with `"published": false` and `"refusal": "pinned"`.

To let uploads publish again, unpin the version: on the **Versions** page,
select **Unpin** in the version's actions menu. Through the API, the token
needs the `project.version.rollback` capability:

```bash
curl -s -X DELETE https://docs-admin.example.com/api/v3/projects/$PROJECT/versions/$VERSION/pin -H "Authorization: Bearer $DOCUP_TOKEN"
```

To publish one upload over the pin and leave the pin in place, add
`-F publish_over_pin=1` to the upload. An upload made by hand in the dashboard
always publishes.

### Upload to a version made of several components

A version can need more than one component. Until each required one has a build,
an upload is refused with `composition.required_mount_unresolved`, and DocUp
keeps the files. The upload that completes the set publishes the version with
all of them.

### Approve an upload to a release

A release, such as `v2.1`, keeps serving what it serves until somebody
approves a change. Its first upload is published straight away. A later upload
is held, and the upload answers that it is waiting for approval.

If the release shows other components too, each stays at the build it had when
the release was last published. A new build of one of them changes nothing the
release serves.

To publish it, open the project's **Versions** page. Under
**Waiting for approval**, select **Approve and publish** beside the version.
To keep the version as it is, select **Reject**. Either needs the same
permission as uploading, and both are recorded in the audit log.

From your pipeline, approve the held upload with:

```bash
DECISION=approve
curl -s -X POST https://docs-admin.example.com/api/v3/projects/$PROJECT/versions/$VERSION/held-change/$DECISION -H "Authorization: Bearer $DOCUP_TOKEN"
```

Set `DECISION=reject` to reject it instead. Only the newest held upload is
decided: an older one still waiting is rejected as superseded.

## Archive formats

An upload must be a **zip, a tar, or a gzipped tar** file. DocUp accepts no
other format.

Inside the archive, DocUp publishes these six directories and nothing
else:

| Directory | What it holds |
|---|---|
| `html/` | The documentation site. It must have an `index.html` at its top, unless `openapi/` holds an API document. |
| `pdf/` | Exactly one PDF file. |
| `epub/` | Exactly one EPUB file. |
| `htmlzip/` | Exactly one zip file, for reading offline. |
| `nav/` | The navigation data that the theme reads. |
| `openapi/` | OpenAPI documents, each published as an API reference. See [API documents](#api-documents). |

Each single-file directory holds one file. Two PDF files are refused as
`contract.multiple_pdf_files`, rather than DocUp choosing one for you.

A tar must end with its end-of-archive block, which every tar program writes.
A tar that stops without one was cut short, by a job that was stopped or a
full disk, and is refused as `contract.unreadable_archive` rather than
published with its later pages missing.

🛑 **Write every page as UTF-8.** DocUp serves pages as UTF-8, whatever their
`<meta charset>` says. A page in another encoding, such as ISO-8859-1 or
Shift_JIS, is published as built, but every character outside ASCII in it
displays wrongly, and the reader chrome is not added to the version. The
build's chrome warning names those pages.

## Size limits

| Limit | Default | Setting | Refusal |
|---|---|---|---|
| Files in one build | 50,000 | `DOCUP_ARTIFACT_MAX_FILES` | `contract.file_count_exceeded` |
| One file | 1 GB | `DOCUP_ARTIFACT_MAX_FILE_BYTES` | `contract.file_size_exceeded` |
| The whole site, uncompressed | 5 GB | `DOCUP_ARTIFACT_MAX_TOTAL_BYTES` | `contract.total_size_exceeded` |
| The uploaded archive | 1 GB | `DOCUP_ARTIFACT_MAX_ARCHIVE_BYTES` | HTTP `413` |
| Compression ratio | 100:1 | `DOCUP_ARTIFACT_MAX_COMPRESSION_RATIO` | `contract.compression_ratio_exceeded` |
| One path | 900 bytes | None | `contract.filename_too_long` |
| One part of a path | 255 bytes | None | `contract.filename_too_long` |

🛑 **The archive limit and the site limit are two
different numbers and both apply.** 1 GB limits what you send, and 5 GB
limits what it unpacks to. A
40 KB archive could unpack to fill a disk, which is what the compression
ratio limit is for. DocUp checks the ratio while it unpacks, so it refuses
such an archive before writing it.

An archive has an hour to arrive, and DocUp gives up on one that sends nothing
for 30 seconds.

## What is always refused

These are not limits, and no setting allows them:

- **A symbolic link or a hard link**: `contract.symlink_rejected` and
  `contract.hardlink_rejected`. A link would point somewhere else when the
  file is served, and DocUp never reads a file's contents to check where.
- **A path that leaves the archive's top directory**, whether absolute or
  through `../`: `contract.path_escapes_root` and `contract.absolute_path`.
- **A backslash or a control character in a name**:
  `contract.backslash_in_name` and `contract.control_character_in_name`.
- **A name that is not UTF-8**, such as one written in Latin-1:
  `contract.name_not_utf8`. Rename the file, or build on a machine whose file
  names are UTF-8.
- **A name that is both a file and a folder**, such as `html/a` beside
  `html/a/b.html`: `contract.names_collide`. A disk cannot hold both.
- **A reserved file name**, such as a Windows device name like `CON`:
  `contract.reserved_filename`. DocUp refuses these on every server, because
  readers download sites as well as read them.
- **Two entries with the same name**: `contract.duplicate_entry`. An archive
  that holds two files at one path has no right answer to "which file is
  this?".
- **HTML that is already compressed**, such as `page.html.gz`:
  `contract.compressed_html_refused`. The web server compresses pages itself,
  for readers whose browsers ask for it.

File names may contain spaces, accents and any other letters: `Screen Shot.png`
and `café.html` are served at `Screen%20Shot.png` and `caf%C3%A9.html`, which is
what a browser asks for by itself.

🛑 **A name that contains `%`, `?`, `#`, `;` or `\` cannot be opened.** DocUp
publishes the build, but refuses every address for that file. Rename it.

## API documents

Each file directly under `openapi/` named `<name>.json`, `<name>.yaml` or
`<name>.yml` is one API reference. Files in folders below it, such as
`openapi/schemas/pet.yaml`, are only there for a document to point at with
`$ref`.

- **The name** is lowercase letters, digits and hyphens, starting with a
  letter or a digit, at most 63 characters. It becomes part of the
  reference's address. Anything else directly under `openapi/` is refused as
  `contract.openapi_invalid_name`, and two documents with one name, such as
  `api.json` and `api.yaml`, as `contract.openapi_duplicate_name`.
- **The version** is Swagger 2.0, or OpenAPI 3.0, 3.1 or 3.2, read from the
  document's `swagger` or `openapi` field. Any other is refused as
  `contract.openapi_unsupported_version`.
- **A `$ref`** may point into the same document, or to another file under
  `openapi/` by a relative path, such as `../schemas/pet.yaml#/Pet`. DocUp
  combines them into one document when it publishes. A discriminator's
  `mapping` may name a file in the same way, and is rewritten with it.
- **A value is kept as you wrote it.** A `$ref` inside an `example`, a
  `default`, a `const`, an `enum` or an example's `value` is data, and is
  never followed. An unquoted date or time in YAML, such as
  `2020-01-01T00:00:00Z`, keeps its text.

DocUp checks each document against the OpenAPI schema for its version, and
reports what it finds in the build log and in the upload's result. What it
finds never stops a document being published.

| Limit | Default | Setting | Refusal |
|---|---|---|---|
| One file under `openapi/` | 16 MiB | `DOCUP_OPENAPI_MAX_FILE_BYTES` | `contract.openapi_file_too_large` |
| All of `openapi/` | 64 MiB | `DOCUP_OPENAPI_MAX_TOTAL_BYTES` | `contract.openapi_total_too_large` |
| Files under `openapi/` | 200 | `DOCUP_OPENAPI_MAX_FILES` | `contract.openapi_too_many_files` |
| How deep a document nests | 128 levels | `DOCUP_OPENAPI_MAX_DEPTH` | `contract.openapi_too_deep` |

These four limits can be lowered and never raised.

A document is many times its size once DocUp has read it, about fifteen
times. If reading one would need more memory than the installation allows,
it is refused as `contract.openapi_memory_exceeded`. The operator sets that
memory with `DOCUP_OPENAPI_MEMORY_MB`, 384 by default, which is enough for one
document at the 16 MiB limit. Unlike the four limits above, it can be raised.

🛑 **DocUp never fetches anything a document points at.** It refuses:

- a `$ref` to a URL or another host, such as `https://…` or `file:…`:
  `contract.openapi_ref_remote`;
- a `$ref` by absolute path, or one that leaves `openapi/` through `../`:
  `contract.openapi_ref_escape`;
- a `$ref` to a file or a place in it that does not exist:
  `contract.openapi_ref_missing`;
- a `$ref` that is not a JSON pointer, or names a file that is not JSON or
  YAML: `contract.openapi_ref_unsupported`.

It also refuses a YAML anchor or alias (`contract.openapi_yaml_alias`), more
than one YAML document in a file (`contract.openapi_multiple_documents`), a
file that is not valid JSON or YAML (`contract.openapi_unparseable`), and a
document that would grow too large once combined
(`contract.openapi_bundle_too_large`).

`html/openapi/` belongs to DocUp, which writes each reference there. A site
that has files there is refused as `contract.openapi_reserved_path`.

## Raise a limit

The operator raises a limit by setting the matching setting in `.env`. Each
limit protects something different:

- **Files in one build** limits how long one upload can keep a worker busy.
  Raising it lets one project delay another project's builds.
- **Compression ratio** is the only check between a small upload and a full
  disk.
- **The whole site** is a disk-space decision, and nothing more.

Raise a limit to a number you choose. None of the settings accepts `0` or an
empty value to mean "unlimited".

🛑 **PHP has its own upload limits.** PHP's `upload_max_filesize` and
`post_max_size` must be at least `DOCUP_ARTIFACT_MAX_ARCHIVE_BYTES`, or PHP
refuses a large upload before DocUp sees it, with PHP's error, not DocUp's.
The shipped image sets both to 1 GB, which matches the default archive limit
and does not follow the setting. `docup:doctor` does not check this.

So to accept an archive larger than 1 GB, raise PHP's limits too. Write them
to a file beside `compose.yaml`, for example `php-uploads.ini`:

```ini
upload_max_filesize=2G
post_max_size=2G
```

Mount it into the `app` service with a Compose file of your own, for example
`compose.uploads.yaml`:

```yaml
services:
  app:
    volumes:
      - ./php-uploads.ini:/usr/local/etc/php/conf.d/40-docup-uploads.ini:ro
```

Add `compose.uploads.yaml` to `COMPOSE_FILE` in `.env`, then run
`docker compose up -d`. The file is read after the image's own, so its values
win.

## Next steps

- [Builds](builds.md): let DocUp build the site from your repository
  instead.
- [Writing for DocUp](index.md): configure your repository with
  `.docup.yaml`.
