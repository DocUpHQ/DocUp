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

## Archive formats

An upload must be a **zip, a tar, or a gzipped tar** file. DocUp accepts no
other format.

Inside the archive, DocUp publishes these five directories and nothing
else:

| Directory | What it holds |
|---|---|
| `html/` | The documentation site. It must have an `index.html` at its top. |
| `pdf/` | Exactly one PDF file. |
| `epub/` | Exactly one EPUB file. |
| `htmlzip/` | Exactly one zip file, for reading offline. |
| `nav/` | The navigation data that the theme reads. |

Each single-file directory holds one file. Two PDF files are refused as
`contract.multiple_pdf_files`, rather than DocUp choosing one for you.

## Size limits

| Limit | Default | Setting | Refusal |
|---|---|---|---|
| Files in one build | 50,000 | `DOCUP_ARTIFACT_MAX_FILES` | `contract.file_count_exceeded` |
| One file | 1 GB | `DOCUP_ARTIFACT_MAX_FILE_BYTES` | `contract.file_size_exceeded` |
| The whole site, uncompressed | 5 GB | `DOCUP_ARTIFACT_MAX_TOTAL_BYTES` | `contract.quota_exceeded` |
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

## What is always refused

These are not limits, and no setting allows them:

- **A symbolic link or a hard link**: `contract.symlink_rejected` and
  `contract.hardlink_rejected`. A link would point somewhere else when the
  file is served, and DocUp never reads a file's contents to check where.
- **A path that leaves the archive's top directory**, whether absolute or
  through `../`: `contract.path_escapes_root` and `contract.absolute_path`.
- **A backslash or a control character in a name**:
  `contract.backslash_in_name` and `contract.control_character_in_name`.
- **A reserved file name**, such as a Windows device name like `CON`:
  `contract.reserved_filename`. DocUp refuses these on every server, because
  readers download sites as well as read them.
- **Two entries with the same name**: `contract.duplicate_entry`. An archive
  that holds two files at one path has no right answer to "which file is
  this?".
- **HTML that is already compressed**, such as `page.html.gz`:
  `contract.compressed_html_refused`. The web server compresses pages itself,
  for readers whose browsers ask for it.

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
The shipped image sets all three together. If you use your own `php.ini`, set
them together too. `docup:doctor` does not check this.

## Next steps

- [Builds](builds.md): let DocUp build the site from your repository
  instead.
- [Writing for DocUp](index.md): configure your repository with
  `.docup.yaml`.
