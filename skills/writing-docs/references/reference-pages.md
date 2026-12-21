# Reference pages

A reference page is looked up, not read. Its reader wants one fact and leaves with it. What makes that quick is sameness: every entry has the same facts, in the same order, laid out the same way.

## The page

1. **Title:** the thing, as people search for it: "Configuration file", "`ferry sync`".
2. **What it is**, where it lives and when it takes effect, in one to three sentences.
3. **A small, complete example** of the usual case.
4. **Rules that apply to every entry**, once: units, defaults, which source wins, what happens to an unknown key.
5. **The entries.**
6. **Links to the guides** that use them. Reference says what; guides say how.

Take the entries from the source: the schema, the code or `--help`. If the project can generate the page, generate it, and check it in the build.

## The entry

````markdown
### `retention.days`

How many days Ferry keeps a snapshot before it deletes it.

| Type | Default | Required |
|---|---|---|
| integer | `30` | No |

From `1` to `365`, or `0` to keep every snapshot. A change applies to new snapshots only.

```yaml
retention:
  days: 90
```
````

In order: the name as typed, what it is, its type and default, what it accepts, how it behaves at its limits, an example, and any warning that belongs to it alone. Leave out what does not apply.

## Describing things

Start with what it is or does. Never "This field is used to…".

| Kind | Pattern | Example |
|---|---|---|
| A value | A noun phrase | "Name shown at the top of the list." |
| On or off | "Set to `true` to…" | "Set to `true` to skip hidden files." |
| One of a set | Each value, with its meaning | "`daily`: once a day, at `schedule.time`." |
| A number | Its range and unit | "Attempts before Ferry stops, from 0 to 10." |
| A time | Its format and time zone | "When it finished, in ISO 8601 and UTC." |
| Deprecated | What to use, and when it goes | "Deprecated. Use `retention.days`. Removed in 3.0." |

Then say what causes an error, and when the setting is ignored.

- **Order entries** as the file or the command orders them. For a long flat list, use the alphabet.
- **Repeat, do not refer.** When a field appears twice, describe it twice, word for word. Readers land on one entry from a search.

## Settings in an application

Follow the screen. For each setting: its label as shown, what it does, its choices and default, who can change it, and when a change takes effect.

## A command

Give each command its own page: what it does, **Usage**, **Arguments**, **Options**, **Examples**, **Exit codes**, and **See also**. Show the short and long forms of an option together. Name the setting or environment variable that does the same, and say which one wins.

Many table formats cannot hold a vertical bar in a cell, even inside code. Write `--compress LEVEL`, and list the levels in the description.

## An API

If the API has an OpenAPI description, write the reference there and let the documentation tool draw it: the `openapi-docs` skill says how. Around it, write the pages an API description has no place for: signing in, errors, paging, limits on requests, retries, versions and a quickstart.

For each operation:

- **Title:** a verb and a resource, with the same verbs throughout: Create, Get, List, Update, Delete.
- **What it does**, in one sentence, then what a caller must know: side effects, and whether it is safe to repeat.
- **Parameters**, each as an entry.
- **What it returns**, and the errors worth handling.
- **An example** request that runs, and its whole response.

For errors, use a table: the code, what it means for the caller, and what to do.

## Before you publish

- Every entry has the same facts in the same order.
- A type has one name everywhere: always `integer`, never sometimes `int`.
- Defaults and limits are values, not adjectives.
- Every example runs as written.
