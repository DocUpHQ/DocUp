# Your first project

From a fresh installation to a page a browser can read, in six commands. The
dashboard lists and configures projects but has no form that creates one, so
this goes through the API, from the host the stack runs on, with `curl` and
`jq`.

Every command below is run exactly as written by a test
(`FirstProjectWalkthroughTest`), against the real routes and capabilities. If
a step stops working, CI fails before this page goes stale.

The examples use the shipped local hostnames, `docup.localhost` and
`docup-docs.localhost` on port 8080, and the administrator account
`docup:install` created. Substitute your own.

## 1. An organisation

Everything belongs to an organisation, and a fresh installation has none. The
installation owner creates the first one and becomes its administrator:

```bash
docker compose exec -T app php artisan docup:organisations:create acme "Acme" --as=you@example.com
```

Or, signed in to the dashboard as the owner, open **Installation →
Organisations** and fill in the form. Both do the same thing: the organisation
is created and the person creating it becomes its administrator, in one step
that either happens completely or not at all. The same page lists every
organisation on the installation.

## 2. A token

The token carries exactly what this walk needs and nothing else. It is
printed once:

```bash
TOKEN=$(docker compose exec -T app php artisan docup:tokens:create you@example.com acme --name=first-project --capability=project.create --capability=project.update --capability=project.visibility.update --capability=project.version.publish --json | jq -r .token)
```

## 3. The project

`public`, so the page at the end can be read without signing in. A project
gets its address, `handbook.docup-docs.localhost`, the moment it exists.

```bash
PROJECT=$(curl -s -X POST http://docup.localhost:8080/api/v3/projects -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"slug":"handbook","name":"Handbook","visibility":"public"}' | jq -r .data.id)
```

## 4. A version, opened

A version starts **restricted**, whatever the project's visibility, because
the safe default for something nobody has looked at yet is closed. Open it:

```bash
VERSION=$(curl -s -X POST http://docup.localhost:8080/api/v3/projects/$PROJECT/versions -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"slug":"latest"}' | jq -r .data.id)
```

```bash
curl -s -X PUT http://docup.localhost:8080/api/v3/projects/$PROJECT/versions/$VERSION/visibility -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"visibility":"public"}'
```

Make it the project's default, so the project's own address,
`handbook.docup-docs.localhost`, sends readers to it. A project that builds
from a repository gets a default from its `latest` or `stable` version; one
that only takes uploads needs telling:

```bash
curl -s -X PUT http://docup.localhost:8080/api/v3/projects/$PROJECT/versions/$VERSION/default -H "Authorization: Bearer $TOKEN"
```

## 5. Something to publish

The upload path takes a built site, so the first page needs no repository and
no build. An `html/` directory with an `index.html` at its root is all that is
required. The author guide's *What DocUp will accept* page has the rest:

```bash
mkdir -p site/html && printf '<h1>Hello from DocUp</h1>\n' > site/html/index.html && tar -czf site.tar.gz -C site html
```

```bash
curl -s -X POST http://docup.localhost:8080/api/v3/projects/$PROJECT/versions/$VERSION/uploads -H "Authorization: Bearer $TOKEN" -F archive=@site.tar.gz
```

## 6. Read it

Open <http://handbook.docup-docs.localhost:8080/en/latest/>.

`en` is the version's language, the default, and `latest` is its slug.

## Then: building from a repository

An upload is a publish without a build, and it is all a new installation does.
DocUp can build from a repository instead, once you have [turned building
on](installing.md#building-from-repositories). That gives DocUp control of the
host, so read what it allows first. For a build,
the token also needs `organisation.repository.manage` and
`organisation.component.manage`. Then:

1. `POST /api/v3/repositories` registers the repository. For a private one,
   [connect an account](repositories.md) first.
2. `POST /api/v3/components` creates the component.
3. `POST /api/v3/components/{component}/sources` points the component at the
   repository.
4. `POST /api/v3/projects/{project}/versions/{version}/mounts` mounts the
   component in the version.

There is no "build now" endpoint. A build starts when the repository's push
webhook arrives, or on a schedule (`POST /api/v3/projects/{project}/schedules`).
`/api/v3/openapi.json` describes every request body.
