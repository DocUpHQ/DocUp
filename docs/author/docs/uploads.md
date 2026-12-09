# What DocUp will accept

A build or an upload is refused at **ingest**, before a byte is written
anywhere, and the refusal names the cap it hit. This page is that list. Every
figure here is the shipped default; the environment key beside it is what an
operator changes, and the limits apply to **every project on the installation**
— they are not per-project settings, because a per-project cap is a per-project
negotiation and this product does not have one.

## The caps

| What | Default | Environment key | Refusal |
|---|---|---|---|
| Files in one artifact | 50,000 | `DOCUP_ARTIFACT_MAX_FILES` | `contract.file_count_exceeded` |
| One file | 1 GB | `DOCUP_ARTIFACT_MAX_FILE_BYTES` | `contract.file_size_exceeded` |
| The whole uncompressed tree | 5 GB | `DOCUP_ARTIFACT_MAX_TOTAL_BYTES` | `contract.quota_exceeded` |
| The uploaded archive itself | 1 GB | `DOCUP_ARTIFACT_MAX_ARCHIVE_BYTES` | HTTP `413` |
| Compression ratio | 100:1 | `DOCUP_ARTIFACT_MAX_COMPRESSION_RATIO` | `contract.compression_ratio_exceeded` |
| One path | 900 bytes | — | `contract.filename_too_long` |
| One path segment | 255 bytes | — | `contract.filename_too_long` |

🛑 **The archive cap and the tree cap are different numbers and both apply.**
1 GB bounds what arrives; 5 GB bounds what it becomes. A 40 KB archive can
become a full disk, which is what the ratio is for — it is checked *while*
reading, not after, so a bomb is refused before it is written.

## Formats

An upload is a **zip, a tar, or a gzipped tar**. Nothing else is accepted.

Inside it, DocUp publishes five output directories and no others:

| Directory | What it holds |
|---|---|
| `html/` | the documentation tree. An `index.html` at its root is required |
| `pdf/` | exactly one PDF |
| `epub/` | exactly one EPUB |
| `htmlzip/` | exactly one zip for offline reading |
| `nav/` | the navigation metadata the theme reads |

The single-file directories hold **one** file each. Two PDFs is
`contract.multiple_pdf_files`, not a choice DocUp makes for you.

## What is refused outright, at any size

These are not caps and raising a number does not help:

- **A symlink or a hard link.** `contract.symlink_rejected`,
  `contract.hardlink_rejected`. A link in an artifact is a path that resolves
  somewhere else at serve time, and the serving path never reads an artifact's
  bytes to find out where.
- **A path that leaves the root**, absolute or `../`-relative.
  `contract.path_escapes_root`, `contract.absolute_path`.
- **A backslash or a control character in a name.**
  `contract.backslash_in_name`, `contract.control_character_in_name`.
- **A reserved filename** — the Windows device names, which are refused
  whatever your server runs, because an artifact is downloaded as often as it
  is served. `contract.reserved_filename`.
- **Two entries with the same name.** `contract.duplicate_entry`. An archive
  that answers "what is at this path" twice has no correct answer.
- **Pre-compressed HTML.** `contract.compressed_html_refused`. The edge
  negotiates encoding itself; a `.html.gz` in the tree is served to somebody
  who did not ask for gzip.

## If you need a bigger cap

Raise the key, and know what it buys. The file count bounds how long one
ingest can occupy a worker, so raising it makes one project able to delay
another's build. The ratio is the only thing between a small upload and a full
disk. The total is a disk-space decision and nothing more.

An operator raising a cap should raise it to a number they chose, not to
remove the cap: none of these accepts `0` or an empty value as "unlimited".

🛑 **`DOCUP_ARTIFACT_MAX_ARCHIVE_BYTES` is not the only number in that path.**
PHP's own `upload_max_filesize` and `post_max_size` must meet it, or the upload
is refused by PHP before DocUp sees it — with PHP's error, not DocUp's. The
shipped image sets all three together; an operator with their own php.ini must
do the same. `docup:doctor` does not currently check this, which is why it is
written here.
