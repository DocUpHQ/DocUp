# Roles and capabilities

What each dashboard role lets a person do, and how to give someone a role. This
page is about the people who run DocUp and its projects. Who can **read** a
page of documentation is decided separately: see [Who can read your
documentation](access.md).

## How roles work

DocUp has ten fixed roles. Each role holds a fixed set of **capabilities**:
named permissions, such as `project.version.publish`. You cannot create a role,
and a role's capabilities change only with a new release of DocUp.

- **A role applies at one level**: the installation, an organisation or a
  project. A project role reaches only that project. An organisation role
  reaches every project in the organisation, unless a project has stopped
  inheriting organisation roles.
- **A person can hold several roles.** Each role gives what it says, and
  nothing more.
- **An API token carries capabilities, not roles.** A token gets the
  capabilities chosen when it is created, and never one its creator does not
  hold. No token can carry a capability that administers the whole
  installation.
- **A token invites only to a role it could give.** With
  `organisation.member.invite` alone it invites plain members. To invite to
  another role it also needs `organisation.role.assign`, or
  `project.role.assign` for a role on a project.

## The roles

Three roles apply to the whole installation:

| Role | What it is for |
|---|---|
| Installation owner (`installation_owner`) | Runs the installation: organisations, settings and health. Can open emergency read access to a project. |
| Security administrator (`installation_security_admin`) | Manages identity providers and exports the audit log, which the owner cannot do. |
| Installation auditor (`installation_auditor`) | Looks across the installation without changing it. |

The other seven apply to an organisation or a project:

| Role | What it is for |
|---|---|
| Administrator | Runs the organisation: invites and removes people, gives roles, manages and deletes projects, and manages repositories, domains, teams, webhooks and API tokens. Reads the audit log. |
| Member | Sees the organisation and its projects, and can create new projects. |
| Auditor | Looks without changing: sees every project, reads the audit log, and can test who can read what. |
| Project administrator | Runs one project: its settings, who can read it, roles on it, publishing and rolling back versions, and its API tokens. Can test who can read what, and can delete the project. |
| Maintainer | Looks after one project: changes its settings, publishes versions and rolls them back. Can test who can read what. |
| Writer | Publishes new versions of one project. |
| Reader | Sees one project in the dashboard, and reads it when it is private. |

Somebody whose only roles are on projects sees those projects in the
organisation's project list, and no others. The organisation's administrators,
members and auditors see every project listed, except a project that has turned
off organisation roles and that they cannot open.

The dashboard's **Members** page shows the same descriptions: select **What can
each role do?**

## Give someone a role

To give a role to someone who already has an account in the organisation:

1. In the dashboard's sidebar, select **Members**.
2. Under **Give somebody a role**, choose the **Person** and the **Role**. For a
   project role, choose the **Project** too.
3. Select **Give role**. The dashboard shows **Role given.**

To bring in someone new, use **Invite somebody** on the same page. Enter their
**Email address**, choose their role, and select **Create invitation**. DocUp
gives you a link to send them. It works once, for that address, for 14 days,
and DocUp shows it only once.

To take a role away, select **Remove** beside it. The person loses what the role
gave them at once. DocUp refuses to remove an organisation's last
administrator, or the installation's last owner: give the role to someone else
first.

## Require a second approver for project inheritance

A project inherits its organisation's roles unless an administrator opts it
out. To make that change wait for a second, different administrator, turn on
the rule:

```bash
docker compose exec app php artisan docup:organisations:inheritance-approval acme on --as admin@example.com
```

🛑 One administrator can turn the rule off again, at once, without a second
person. The rule stops one administrator changing a project alone by mistake;
it does not stop one who means to. Each step, turning it off, the change and
turning it back on, is in the audit log under
`organisation.inheritance_approval.changed` and
`project.role_inheritance.changed`. Review those entries if your organisation
relies on the rule.

## The security administrator

Two capabilities are kept out of the installation owner's role:
`installation.idp.manage` and `installation.audit.export`. The installation's
security administrator holds them instead, so that one account cannot both
change the identity provider and export the record of having done so. On an
installation run by one person, that person can hold both roles.

The security administrator exports the audit log from **Installation** >
**Audit export** in the dashboard. A background worker writes the file, and
an email says when it is ready to download, if the installation can send email.
DocUp deletes the file after two days, or after
`DOCUP_AUDIT_EXPORT_RETENTION_DAYS`. The audit log records both the request and
the download. [The audit log](audit.md) explains what it contains.

## Every capability

This table is generated from the code that enforces it, so it cannot disagree
with what DocUp does.

<!-- BEGIN GENERATED: capability-matrix -->

| Capability | What it allows | Held by |
|---|---|---|
| `installation.settings.update` | Change installation-wide settings. | `installation_owner` |
| `installation.user.manage` | Give and take installation-wide roles. | `installation_owner` |
| `installation.organisation.create` | Create organisations. | `installation_owner` |
| `installation.idp.manage` | Configure identity providers. Held apart from the owner role. | `installation_security_admin` |
| `installation.audit.export` | Export the audit log. Held apart from the owner role. | `installation_security_admin` |
| `organisation.view` | View an organisation and its projects. | `installation_owner`, `installation_security_admin`, `installation_auditor`, `org_admin`, `org_member`, `org_auditor` |
| `organisation.update` | Change organisation settings. | `installation_owner`, `org_admin` |
| `organisation.delete` | Delete an organisation. | `installation_owner`, `org_admin` |
| `organisation.member.invite` | Invite people to an organisation. | `installation_owner`, `org_admin` |
| `organisation.member.remove` | Remove members from an organisation. | `installation_owner`, `org_admin` |
| `organisation.role.assign` | Assign organisation-scoped roles. | `installation_owner`, `org_admin` |
| `organisation.team.manage` | Create teams and manage their membership. | `installation_owner`, `org_admin` |
| `organisation.repository.manage` | Connect and disconnect source repositories. | `installation_owner`, `org_admin` |
| `organisation.component.manage` | Register components, attach their sources and set the minimum access each one requires. | `installation_owner`, `org_admin` |
| `organisation.domain.manage` | Add, prove, mount and release custom domains. | `installation_owner`, `org_admin` |
| `organisation.collection.manage` | Create collections and decide which projects they present. | `installation_owner`, `org_admin` |
| `organisation.webhook.manage` | Register outgoing webhook endpoints, rotate their secrets and replay deliveries. | `installation_owner`, `org_admin` |
| `project.view` | View a project in the dashboard. | `installation_owner`, `installation_security_admin`, `installation_auditor`, `org_admin`, `org_member`, `org_auditor`, `project_admin`, `project_maintainer`, `project_writer`, `project_reader` |
| `project.create` | Create projects within an organisation. | `installation_owner`, `org_admin`, `org_member` |
| `project.update` | Change project settings other than visibility. | `installation_owner`, `org_admin`, `project_admin`, `project_maintainer` |
| `project.delete` | Delete a project. | `installation_owner`, `org_admin`, `project_admin` |
| `project.role.assign` | Assign project-scoped roles. | `installation_owner`, `org_admin`, `project_admin` |
| `project.visibility.update` | Change who can read a project. | `installation_owner`, `org_admin`, `project_admin` |
| `project.policy.simulate` | Prove what any identity may read, with the policy simulator. | `installation_owner`, `installation_security_admin`, `installation_auditor`, `org_admin`, `org_auditor`, `project_admin`, `project_maintainer` |
| `project.inheritance.override` | Opt a project out of organisation role inheritance. | `installation_owner`, `org_admin` |
| `project.version.publish` | Publish an artifact tree to a project version. | `installation_owner`, `org_admin`, `project_admin`, `project_maintainer`, `project_writer` |
| `project.version.rollback` | Roll a version back to an earlier revision, pinning it. | `installation_owner`, `org_admin`, `project_admin`, `project_maintainer` |
| `audit.read` | Read the audit log. | `installation_owner`, `installation_security_admin`, `installation_auditor`, `org_admin`, `org_auditor`, `project_admin` |
| `token.mint` | Mint dashboard API tokens. | `installation_owner`, `org_admin`, `project_admin` |
| `token.revoke` | Revoke dashboard API tokens. | `installation_owner`, `installation_security_admin`, `org_admin`, `project_admin` |

<!-- END GENERATED: capability-matrix -->

## Next steps

- [Dashboard sign-in](authentication.md): how a person proves who they are.
- [Check your access rules](assurance.md): require two-step sign-in for
  administrative roles.
- [Command line](cli.md): the commands an operator runs on the server, which
  these roles do not govern.
