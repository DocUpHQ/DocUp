# Publishing an API reference

This page helps you publish an OpenAPI document as an API reference: a page
readers can browse, search and link to, with your project's branding. DocUp
draws it with ReDoc or with Swagger UI, from your documentation's own address,
and sends nothing to anyone else.

You need an OpenAPI document: Swagger 2.0, or OpenAPI 3.0, 3.1 or 3.2, in JSON
or YAML.

## Add the document to your upload

1. Put the document in a folder called `openapi` at the top of your upload,
   beside `html`:

    ```text
    html/
      index.html
    openapi/
      petstore.yaml
    ```

2. Name the file `<name>.json`, `<name>.yaml` or `<name>.yml`. The name is
   lowercase letters, digits and hyphens, such as `petstore` or `orders-v2`.
   It becomes part of the reference's address.

3. Upload the archive as usual. See [What DocUp will accept](uploads.md) for
   how to upload from your CI.

The reference is at `openapi/<name>/` in the version, such as
`/en/latest/openapi/petstore/`. It appears in the version's navigation, under
its own title, with its tags and then its operations.

An upload can hold only an `openapi` folder. DocUp then writes the version's
home page itself: the reference, when there is one, or a list of them.

## Split a document across files

A document can point at other files in the `openapi` folder with `$ref`,
by a path relative to the file that points:

```yaml
paths:
  /pets:
    $ref: paths/pets.yaml
components:
  schemas:
    Pet:
      $ref: schemas/pet.yaml
```

DocUp combines them into one document when it publishes, so readers fetch one
file. Only the files directly in `openapi` are references. Files in folders
below it are there for a `$ref` to point at.

🛑 A `$ref` must stay inside the `openapi` folder. DocUp never fetches a URL a
document names, and refuses the upload if a `$ref` is a URL, an absolute path
or a path that leaves the folder. [What DocUp will accept](uploads.md#api-documents)
lists each refusal and its identifier.

## Build it with DocUp

If DocUp builds your documentation, copy the document into the output folder
after the build, with one line in `.docup.yaml`:

```yaml
build:
  jobs:
    post_build:
      - mkdir -p $DOCUP_OUTPUT/openapi && cp api/openapi.yaml $DOCUP_OUTPUT/openapi/api.yaml
```

Your other files under `api/` that the document points at are copied the
same way.

## What readers get

- **Search.** The search box finds each operation by its summary, its
  description, its path, its `operationId`, its tags and the names of its
  parameters, and goes straight to it.
- **Links to an operation.** Every operation has an address that works
  whichever viewer draws the page: `#op/<operationId>`, or
  `#op/<method>-<path>` for an operation with no `operationId`. A link to
  `/en/latest/openapi/petstore/#op/listPets` keeps working if the project
  changes viewer.
- **The document.** Each reference page links to `openapi.json`, the combined
  document, which readers can download. It is protected exactly as the page
  is.

DocUp checks each OpenAPI 3.1 and 3.2 document against the OpenAPI schema and
reports what it finds in the build log and in the upload's result. What it
finds never stops the reference being published, because both viewers draw
documents that the schema would reject.

## Choose the viewer

ReDoc draws references unless the project chooses Swagger UI. A project
administrator chooses on the project's **API references** page in the
dashboard, for the whole project or for one reference. The next page load
uses the new viewer. Nothing is rebuilt.

## Next steps

- [What DocUp will accept](uploads.md): the limits on API documents, and each
  refusal's identifier.
- [Navigation](navigation.md): how the reference sits in a composed project's
  navigation.
