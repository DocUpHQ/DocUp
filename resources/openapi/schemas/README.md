# OpenAPI Initiative schemas

The JSON Schemas DocUp checks an OpenAPI document against when it publishes
one (SPEC 8.23.2). The check is advisory: what it finds is reported and never
refuses a document.

| File | Source | Licence |
|---|---|---|
| `oas-3.1-2022-10-07.json` | <https://spec.openapis.org/oas/3.1/schema/2022-10-07> | Apache-2.0, the OpenAPI Initiative |
| `oas-3.2-2025-09-17.json` | <https://spec.openapis.org/oas/3.2/schema/2025-09-17> | Apache-2.0, the OpenAPI Initiative |

Each file is the upstream one, byte for byte, so it can be checked against its
source. `App\Artifacts\OpenApi\AdvisoryValidator` registers each by its own
`$id`, so the validator never fetches anything, and makes one substitution as
it loads them, for the reason given there.

To add a version, download its schema from `spec.openapis.org`, name it
`oas-<version>-<date>.json` after its `$id`, and add the `$id` to
`AdvisoryValidator::SCHEMAS`.
