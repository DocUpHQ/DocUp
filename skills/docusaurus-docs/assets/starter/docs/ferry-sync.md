---
title: ferry sync
description: Every argument, option and exit code of ferry sync.
---

# ferry sync

Copies changes between two folders, in both directions, until they match.

## Usage

```bash
ferry sync [options] <first> <second>
```

## Arguments

| Argument   | What it is                                                        |
|------------|-------------------------------------------------------------------|
| `<first>`  | A folder: a path on this computer, or `host:path` on another one. |
| `<second>` | The folder to match it with, in the same form.                    |

## Options

| Option              | What it does                                                     | Default  |
|---------------------|------------------------------------------------------------------|----------|
| `--dry-run`         | Lists the changes, and makes none of them.                       | Off      |
| `--exclude PATTERN` | Skips paths that match the pattern. Repeat it for more patterns. | None     |
| `--max-size SIZE`   | Skips files larger than the size, such as `500MB`.               | No limit |

:::tip

To use the same options every time, put them in `ferry.yaml` instead.

:::

## Exit codes

| Code | Meaning                                            |
|------|----------------------------------------------------|
| `0`  | The folders match.                                 |
| `1`  | Some files were not copied. The output lists them. |
| `2`  | The sync did not start.                            |
