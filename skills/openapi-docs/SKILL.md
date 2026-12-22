---
name: openapi-docs
description: Write and improve an API reference as an OpenAPI description, and publish it beside a documentation site. Covers what to write in summaries, descriptions, parameters, responses, errors and examples, splitting a description across files, checking it, and the guide pages an API needs around its reference. Use it when a project has an OpenAPI or Swagger file, or when someone asks for API documentation, an API reference or an openapi.yaml. Use writing-docs with it for the guide pages.
license: Apache-2.0
compatibility: Checking a description needs Node.js 22 or later. Writing one needs nothing.
metadata:
  author: The DocUp contributors
  homepage: https://docup.co.uk
---

# API references with OpenAPI

An OpenAPI description is a YAML or JSON file that says what an API accepts and returns. A viewer draws the reference from it. So the quality of the reference is the quality of what you write in the file.

## Find out what exists

- Look for `openapi.yaml`, `openapi.json` or `swagger.json`, and for a framework that writes one from the code, such as FastAPI, springdoc or NestJS.
- **If the code writes the file, change the code, not the file.** Its comments and annotations are where the words belong. An edit to the file is lost the next time it is written.
- If there is no description, read the routes, the validation rules and the tests. Then write it to match what the API does, not what somebody meant it to do.

To start one, copy `assets/starter/openapi`. It is a small description of an invented API, with two operations, a schema in its own file, and errors. Replace all of it.

## What to write, and where

| Field | What to write |
|---|---|
| `info.description` | What the API is for, how to sign in, and the rules for every request |
| `tags[].description` | What the group is, in one sentence. A tag is a section of the menu |
| `summary` | The title of the operation: a verb and a resource, such as "List snapshots" |
| `operationId` | A name that never changes, such as `listSnapshots`. Links use it |
| `description` | What it does, then what a caller must know: side effects, limits, whether it is safe to repeat |
| `parameters[].description` | What it is, its unit and its range. Never repeat the name in words |
| `responses` | Success, and every error a caller can do something about |
| `example` | A real request and response that match each other |

Use the same verbs throughout: List, Get, Create, Update, Delete.

Say it in the schema where the schema can say it. `minimum`, `maximum`, `enum`, `default`, `format` and `required` are shown to readers, and checked by tools. A sentence is only read.

## An operation, complete

```yaml
/snapshots/{id}/restore:
  post:
    operationId: restoreSnapshot
    tags: [Snapshots]
    summary: Restore a snapshot
    description: |
      Puts the file back as it was. The file that is there now is replaced, and Ferry keeps a
      snapshot of it first, so you can undo this. Sending the request twice has the same effect
      as sending it once.
    parameters:
      - name: id
        in: path
        required: true
        description: ID of the snapshot to restore.
        schema: { type: integer }
        example: 14
    responses:
      '200':
        description: The snapshot that was restored.
        content:
          application/json:
            schema: { $ref: schemas/snapshot.yaml }
      '404':
        description: No snapshot has this ID. Ferry deletes a snapshot when its retention time ends.
        content:
          application/json:
            schema: { $ref: schemas/error.yaml }
```

An error's description says why it happens and what to do. "Not found" says neither.

## Keep these out

- Real keys, real people and real hosts in examples. Use `YOUR_API_KEY` and `example.com`.
- Operations that are not public. A description is published whole: hiding an operation in the viewer does not remove it from the file that readers can download.

## Split a large description

A `$ref` can point at another file, by a path relative to the file it is in: `$ref: schemas/snapshot.yaml`. Keep every file inside one directory. Never point at a web address, because the reference would then change without you.

## Write the pages around it

A reference answers "what does this accept?" and nothing else. Write these pages in the documentation site, and link them to the operations they use:

- **A quickstart:** get a key, send one request, see the answer.
- **Signing in:** the kinds of key, what each can do, and how to replace one.
- **Errors:** the shape of an error, and a table of codes with what to do about each.
- **Limits and paging**, if the API has them.
- **A guide for each real task** that takes more than one operation.

## Check it

```bash
REDOCLY_TELEMETRY=off npx --yes @redocly/cli@2.91.0 lint openapi/ferry.yaml
```

This finds references that go nowhere, examples that do not match their schemas, and operations with no summary. Fix every error, and read every warning. The starter has one warning, about its `example.com` server, and it goes when you put in the real one.

Then read the result as a caller would. Send at least one of the examples to a test server, and check that the answer has the shape you described.

## Publish it with DocUp

[DocUp](https://docup.co.uk) draws each file directly inside a directory called `openapi` as a reference, beside the documentation site. It accepts Swagger 2.0 and OpenAPI 3.0, 3.1 and 3.2. The file's name becomes part of the address, so use lowercase letters, digits and hyphens: `openapi/ferry.yaml` is served at `/en/latest/openapi/ferry/`.

- **When DocUp builds the site,** copy the directory into the output, in `.docup.yaml`:

  ```yaml
  build:
    jobs:
      post_build:
        - cp -r openapi $DOCUP_OUTPUT/openapi
  ```

- **When you upload the site,** use the `publishing-to-docup` skill, with `--openapi openapi`.

Link to an operation from any page with `#op/` and its `operationId`: `/en/latest/openapi/ferry/#op/restoreSnapshot`. DocUp refuses a `$ref` to a web address, or to a file outside `openapi`.
