# Roles and what they allow

This page is the whole map of what each dashboard role may do. It covers
people who **administer** DocUp. Who may **read** a documentation page is a
different question, decided by a different function, with its own page:
[Who may read it](access.md).

## How it works

DocUp has ten fixed roles. Each holds a fixed set of **capabilities**: named
strings such as `project.version.publish`. You cannot define a new role, and a
role's capabilities change only with a release of DocUp (§12.2). An API
token carries capabilities chosen when it is minted, and minting refuses any
its holder does not have. No token may carry an installation-administrative
capability at all (§8.13.6).

A role is assigned at one scope: the installation, an organisation or a
project. A project role reaches only that project. An organisation role
reaches every project in the organisation, unless a project has opted out of
inheritance (`project.inheritance.override`).

Two capabilities are deliberately kept out of the installation owner's role:
`installation.idp.manage` and `installation.audit.export`. The installation
security admin holds them instead, so that one account cannot both repoint the
identity provider and export the record of having done so (§8.13.2). On a
one-person installation the same person holds both roles, which is allowed.

The security admin exports the log from **Audit export**, linked from the
dashboard's first page. A worker writes the file, and a mail says when it is
ready to download. The file is deleted after two days
(`DOCUP_AUDIT_EXPORT_RETENTION_DAYS`). Asking for an export and downloading it
are both recorded in the log itself.

## The matrix

This table is generated from the code that enforces it, by
`php artisan docup:docs:render`. If it disagrees with what DocUp does, DocUp
is right and the page is out of date, and the build fails until it is
rendered again.

<!-- BEGIN GENERATED: capability-matrix -->

| Capability | What it allows | Held by |
|---|---|---|
| `installation.settings.update` | Change installation-wide settings. | `installation_owner` |
| `installation.user.manage` | Create, suspend and delete user accounts. | `installation_owner` |
| `installation.organisation.create` | Create organisations. | `installation_owner` |
| `installation.idp.manage` | Configure identity providers. Held apart from the owner role (§8.13.2). | `installation_security_admin` |
| `installation.audit.export` | Export the audit log. Held apart from the owner role (§8.13.2). | `installation_security_admin` |
| `organisation.view` | View an organisation and its projects. | `installation_owner`, `installation_security_admin`, `installation_auditor`, `org_admin`, `org_member`, `org_auditor` |
| `organisation.update` | Change organisation settings. | `installation_owner`, `org_admin` |
| `organisation.delete` | Delete an organisation. | `installation_owner`, `org_admin` |
| `organisation.member.invite` | Invite people to an organisation. | `installation_owner`, `org_admin` |
| `organisation.member.remove` | Remove members from an organisation. | `installation_owner`, `org_admin` |
| `organisation.role.assign` | Assign organisation-scoped roles. | `installation_owner`, `org_admin` |
| `organisation.team.manage` | Create teams and manage their membership. | `installation_owner`, `org_admin` |
| `organisation.repository.manage` | Connect and disconnect source repositories (§8.3). | `installation_owner`, `org_admin` |
| `organisation.component.manage` | Register components, attach their sources and set the §8.7.7 access ceiling. | `installation_owner`, `org_admin` |
| `organisation.domain.manage` | Add, prove, mount and release custom domains (§8.10). | `installation_owner`, `org_admin` |
| `organisation.collection.manage` | Create collections and decide which projects they present (§8.2.5, §8.2.6). | `installation_owner`, `org_admin` |
| `organisation.webhook.manage` | Register outgoing webhook endpoints, rotate their secrets and replay deliveries (§8.19.4). | `installation_owner`, `org_admin` |
| `project.view` | View a project in the dashboard. | `installation_owner`, `installation_security_admin`, `installation_auditor`, `org_admin`, `org_member`, `org_auditor`, `project_admin`, `project_maintainer`, `project_writer`, `project_reader` |
| `project.create` | Create projects within an organisation. | `installation_owner`, `org_admin`, `org_member` |
| `project.update` | Change project settings other than visibility. | `installation_owner`, `org_admin`, `project_admin`, `project_maintainer` |
| `project.delete` | Delete a project. | `installation_owner`, `org_admin`, `project_admin` |
| `project.role.assign` | Assign project-scoped roles. | `installation_owner`, `org_admin`, `project_admin` |
| `project.visibility.update` | Change who may read a project (§8.2.10 kill switch). | `installation_owner`, `org_admin`, `project_admin` |
| `project.policy.simulate` | Prove what any identity may read, with the policy simulator (§8.12.25). | `installation_owner`, `installation_security_admin`, `installation_auditor`, `org_admin`, `org_auditor`, `project_admin`, `project_maintainer` |
| `project.inheritance.override` | Opt a project out of organisation role inheritance (§8.2.9). | `installation_owner`, `org_admin` |
| `project.version.publish` | Publish an artifact tree to a project version. | `installation_owner`, `org_admin`, `project_admin`, `project_maintainer`, `project_writer` |
| `project.version.rollback` | Roll a version back to an earlier revision, pinning it (§8.8.5). | `installation_owner`, `org_admin`, `project_admin`, `project_maintainer` |
| `audit.read` | Read the audit log. | `installation_owner`, `installation_security_admin`, `installation_auditor`, `org_admin`, `org_auditor`, `project_admin` |
| `token.mint` | Mint dashboard API tokens. | `installation_owner`, `org_admin`, `project_admin` |
| `token.revoke` | Revoke dashboard API tokens. | `installation_owner`, `installation_security_admin`, `org_admin`, `project_admin` |

<!-- END GENERATED: capability-matrix -->

## Related

- [Who may read it](access.md): reader access, decided by one function.
- [Signing in to the dashboard](authentication.md): how a person proves who
  they are before any of this applies.
- [Command line](cli.md): the operator's commands, which run on the host and
  are not governed by these roles.
