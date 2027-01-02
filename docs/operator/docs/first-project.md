# Publish your first project

In this guide, you create a project, upload a one-page site to it, and read
the page in a browser. You need no repository and no build: DocUp serves a
site that is already built.

The steps use the dashboard. [Publish from a script](#publish-from-a-script)
does the same through the API, for automation.

## Before you start

- **A running installation.** [Install DocUp](installing.md) covers it.
- **The installation owner's account**, which `docup:install` created.

The examples use the trial hostnames, `docup.localhost` and
`docup-docs.localhost` on port 8080. Use your own hostnames if you have them.

## Step 1: Create an organisation

Every project belongs to an organisation, and a new installation has none.

1. Sign in to the dashboard as the installation owner.
2. In the sidebar, under **Installation**, select **Organisations**.
3. Select **New organisation**.
4. Enter a **Name**, such as `Acme`, and an **Address**, such as `acme`. The
   address appears in the dashboard's links as `/o/acme`.
5. Select **Create organisation**.

You become the organisation's administrator, and the dashboard shows
**Created Acme. You are its administrator.**

To do the same from the host, run this command:

```bash
docker compose exec -T app php artisan docup:organisations:create acme "Acme" --as=you@example.com
```

## Step 2: Make a site to publish

DocUp takes a built site as an archive, with the pages in a folder called
`html` and an `index.html` at the top of that folder. This command makes the
smallest such archive, `site.tar.gz`, in the current directory:

```bash
mkdir -p site/html && printf '<h1>Hello from DocUp</h1>\n' > site/html/index.html && tar -czf site.tar.gz -C site html
```

For a real site, the formats and size limits are on *What DocUp will
accept*, in the author guide.

## Step 3: Create the project

1. In the sidebar, select **Projects**, then **New project**.
2. Enter a **Name**, such as `Handbook`, and a **Short name**, such as
   `handbook`. Under the short name, **Its address will be** shows the
   project's address: `handbook.docup-docs.localhost`.
3. Under **Who can read it**, choose **Public**, so that anyone can read the
   page without signing in.
4. Leave **How a page's address is built** as **Language, then version**.
5. Select **Create project**.

The project's **Overview** page opens. The project has an address, but
nothing is published at it yet.

## Step 4: Add a version and upload the site

A **version** is one published copy of the documentation, such as `latest`
or `v2.1`. Each upload is published to a version.

1. On the project's page, select **Versions**, then **Add a version**.
2. Enter `latest` as the **Name**. Leave **Kind** as **Channel** and
   **Language** as `en`.
3. Select **Add version**. The version appears in the list as
   **Nothing published**.
4. In the `latest` row, select **Upload**.
5. Choose `site.tar.gz` as the **Archive**, then select
   **Upload and publish**.

The dashboard shows **The build was uploaded and published to “latest”.**

A **Release** version, unlike `latest`, holds every upload after its first
until somebody approves it: select **Approve and publish** under
**Waiting for approval** on the **Versions** page.

## Step 5: Open the version to readers

A new version can be read by nobody but the people you name, whatever the
project's visibility. That way, nothing is public before someone has checked
it.

1. In the `latest` row, select the **⋯** button, **Actions for latest**,
   then **Change who can read it**.
2. Choose **Public**, then select **Save**.
3. Select **⋯** again, then **Make it the default**.

The default version is where the project's own address sends readers. The
version's row now shows **Default**.

## Step 6: Read it

Open <http://handbook.docup-docs.localhost:8080/en/latest/>.

The page reads **Hello from DocUp**. In the address, `en` is the version's
language and `latest` is its name. The project's own address,
`http://handbook.docup-docs.localhost:8080/`, sends you to the same page,
because `latest` is the default version.

## Publish from a script

The same steps run through the API, from the host the stack runs on, with
`curl` and `jq`. A test runs every command in this section exactly as written,
so they work as shown. Run step 1 and step 2 first.

Create an API token for the organisation. It carries exactly the
capabilities these steps need, and is printed once:

```bash
TOKEN=$(docker compose exec -T app php artisan docup:tokens:create you@example.com acme --name=first-project --capability=project.create --capability=project.update --capability=project.visibility.update --capability=project.version.publish --json | jq -r .token)
```

Create the project, as public:

```bash
PROJECT=$(curl -s -X POST http://docup.localhost:8080/api/v3/projects -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"slug":"handbook","name":"Handbook","visibility":"public"}' | jq -r .data.id)
```

Add the `latest` version, make it public, and make it the default:

```bash
VERSION=$(curl -s -X POST http://docup.localhost:8080/api/v3/projects/$PROJECT/versions -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"slug":"latest"}' | jq -r .data.id)
```

```bash
curl -s -X PUT http://docup.localhost:8080/api/v3/projects/$PROJECT/versions/$VERSION/visibility -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"visibility":"public"}'
```

```bash
curl -s -X PUT http://docup.localhost:8080/api/v3/projects/$PROJECT/versions/$VERSION/default -H "Authorization: Bearer $TOKEN"
```

Upload the archive. The version publishes it straight away:

```bash
curl -s -X POST http://docup.localhost:8080/api/v3/projects/$PROJECT/versions/$VERSION/uploads -H "Authorization: Bearer $TOKEN" -F archive=@site.tar.gz
```

`/api/v3/openapi.json`, on the dashboard host, describes every path: the
capability each needs, the fields each request takes, its query parameters,
and each response. A client generated from it has an argument for every
field. Each feature's page says what the fields mean.

## Build from a repository instead

An upload publishes a site that your own CI built. DocUp can build from a
repository instead, once you [turn building on](installing.md#building-from-repositories).
Building gives DocUp control of the host, so read what it allows first.

To build through the API, the token also needs `organisation.repository.manage`
and `organisation.component.manage`. Then:

1. `POST /api/v3/repositories` registers the repository. For a private
   repository, [connect an account](repositories.md) first.
2. `POST /api/v3/components` creates a component: the part of a project that
   one repository builds.
3. `POST /api/v3/components/{component}/sources` points the component at the
   repository. For documentation in a folder inside it, send that folder as
   `source_path`, such as `"source_path": "docs/guide"`. DocUp reads
   `.docup.yaml` there and builds from there, so one repository can hold
   several documentation sites, one component each. Only the API sets
   `source_path`; the project's page in the dashboard shows it.
4. `POST /api/v3/projects/{project}/versions/{version}/mounts` places the
   component in the version.

A build starts when the repository's push webhook arrives; for a repository
whose webhook is not set up, when DocUp's check of its branches and tags, every
few minutes, finds a new commit; or on a schedule that you add on the
project's **Versions** page, under **Scheduled builds**, or with
`POST /api/v3/projects/{project}/schedules`. To start the first
one yourself, select **Build now** on the project's **Versions** page.

## Next steps

- [Who can read your documentation](access.md): make a project private, or
  readable by some people only.
- [Connect repositories](repositories.md): publish on every push, once
  building is on.
- [Domains and certificates](tls.md): serve the project on your own domain.
