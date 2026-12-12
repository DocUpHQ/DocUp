<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

/**
 * Namespaced dashboard capabilities (§12.2).
 *
 * 🛑 §12.2 requires these to be **enumerable from code**, because auditors ask
 * for the capability matrix and a matrix assembled by reading policy classes is
 * a matrix nobody can trust. {@see Role::capabilities()} maps fixed roles onto
 * these, and `docup:capabilities` renders the table.
 *
 * An enum, not free strings: a typo in a free-string capability check fails
 * **open** if the check is `!in_array(...)` and closed if it is `in_array(...)`,
 * and which one it is depends on the call site. A missing enum case does not
 * compile.
 *
 * §12.2 also says plugins contribute capabilities. They cannot contribute enum
 * cases, so when plugins arrive this enum becomes the *core* contribution to a
 * registry rather than the whole set. That is a deliberate deferral: Phase 02
 * has no plugin system, and a registry with one contributor is harder to read
 * than an enum without being more capable. The seam is {@see Role::capabilities()},
 * which is already the only thing that maps roles to capabilities.
 *
 * Naming is `<area>.<noun>.<verb>`, and the areas are deliberately coarse —
 * capabilities granular enough to express every UI affordance produce a matrix
 * too large to audit, which defeats the point of having one.
 */
enum Capability: string
{
    // ---------------------------------------------------------------- installation
    case InstallationSettingsUpdate = 'installation.settings.update';
    case InstallationUserManage = 'installation.user.manage';
    case InstallationOrganisationCreate = 'installation.organisation.create';

    /**
     * 🛑 §8.13.2 holds these two apart from {@see self::InstallationSettingsUpdate}
     * as a separation of duty: the owner runs the installation, the security
     * admin controls who may assert an identity and who may read the record of
     * what happened. An owner who can silently repoint the IdP at a directory
     * they control, and then export and prune the audit log, is a single point
     * of total compromise.
     *
     * On a fresh single-operator install one person holds both, which is
     * unavoidable and fine — §8.13.2 requires `doctor` to *surface* the
     * combination rather than prevent it.
     */
    case InstallationIdpManage = 'installation.idp.manage';
    case InstallationAuditExport = 'installation.audit.export';

    // ---------------------------------------------------------------- organisation
    case OrganisationView = 'organisation.view';
    case OrganisationUpdate = 'organisation.update';
    case OrganisationDelete = 'organisation.delete';
    case OrganisationMemberInvite = 'organisation.member.invite';
    case OrganisationMemberRemove = 'organisation.member.remove';
    case OrganisationRoleAssign = 'organisation.role.assign';
    case OrganisationTeamManage = 'organisation.team.manage';

    /**
     * The three shared objects §8.19.1 makes reachable through the API, and the
     * reason they are organisation capabilities rather than project ones.
     *
     * 🛑 A repository, a component and a domain all outlive and span projects.
     * §8.7.1 makes component identity repository-independent precisely so one
     * component can be mounted in many projects, and §8.10.3 lets one domain
     * carry mounts for several — so there is no project whose capability could
     * own any of them. Folding them into {@see self::OrganisationUpdate} was
     * the alternative and it would make the §12.2 matrix lie: "change
     * organisation settings" is not "connect a git remote", and an operator
     * reading the matrix would have no way to grant one without the other.
     *
     * 🛑 They arrive in Phase 33 and not earlier for the reason Phase 02 gave
     * for not inventing {@see self::ProjectVersionPublish}: §4.3 forbids a
     * capability before the thing it governs is reachable. Until this phase
     * nothing outside a test could connect a repository, register a component
     * or add a domain — the services existed and had no caller.
     */
    case OrganisationRepositoryManage = 'organisation.repository.manage';

    case OrganisationComponentManage = 'organisation.component.manage';

    case OrganisationDomainManage = 'organisation.domain.manage';

    /**
     * 🛑 Organisation-scoped, because a collection spans projects.
     *
     * §8.2.5 makes a collection a grouping of projects served under one
     * portal, so attaching a project to one changes URLs the collection's
     * owner is responsible for rather than URLs the project's maintainer is.
     * A project-scoped capability would let anybody who may edit a project
     * hang it under somebody else's portal.
     */
    case OrganisationCollectionManage = 'organisation.collection.manage';

    /**
     * 🛑 Organisation-scoped even though an endpoint may name one project.
     *
     * An outgoing webhook is a destination for the installation's events
     * (§8.19.4), and the decision it encodes is "events about us may leave for
     * this URL" — which is an organisation's decision even when the endpoint
     * is then narrowed to one project. A project-scoped capability would let a
     * project maintainer open an egress path the organisation never agreed to,
     * and §12.2's inheritance means they would already hold it.
     */
    case OrganisationWebhookManage = 'organisation.webhook.manage';

    // --------------------------------------------------------------------- project
    case ProjectView = 'project.view';
    case ProjectCreate = 'project.create';
    case ProjectUpdate = 'project.update';
    case ProjectDelete = 'project.delete';
    case ProjectRoleAssign = 'project.role.assign';

    /**
     * Separate from {@see self::ProjectUpdate} because §8.2.10 makes
     * `projects.visibility` the operator's single kill switch, and §8.12.13
     * treats a change to it as an access-stopping event requiring an epoch
     * bump. Someone trusted to edit a project's description is not necessarily
     * trusted to publish it to the world.
     */
    case ProjectVisibilityUpdate = 'project.visibility.update';

    /**
     * 🛑 §8.12.25's policy simulator, held apart from {@see self::ProjectView}.
     *
     * The simulator answers "as this identity, on this URL", and answering it
     * means naming the organisation's reader identities and their reconciled
     * groups (§8.13.7) — a membership list of everybody who has ever signed in
     * to the documentation. §8.22.7 classifies those groups `pseudonymous`, and
     * `project.view` is held by `project_reader`, whose whole job is to read a
     * project in the dashboard rather than to audit who else can.
     *
     * So this is its own capability for the reason
     * {@see self::ProjectVisibilityUpdate} is: the two actions have different
     * blast radii and conflating them would make the narrower role the wider
     * one. §4.3 forbids inventing a capability before the thing it governs
     * exists, which is why it arrives in Phase 26a and not in Phase 02.
     */
    case ProjectPolicySimulate = 'project.policy.simulate';

    /**
     * §8.2.9: the single audited flag that opts a project out of
     * organisation-level role inheritance. It is the only escape from additive
     * inheritance, which is why it is its own capability and not folded into
     * project administration.
     */
    case ProjectInheritanceOverride = 'project.inheritance.override';

    // ------------------------------------------------------- versions and builds

    /**
     * Publish an artifact tree to a project version (§8.8.4, §8.19.6).
     *
     * 🛑 This is the capability Phase 02 deliberately did not invent. Its note
     * on `project_writer` reads: "publishing, versions and builds arrive in
     * Phase 03 and later, and §4.3 forbids inventing a capability before the
     * thing it governs exists". It exists now, so this does.
     *
     * Publishing is the writer's job, which is what finally distinguishes
     * `project_writer` from `project_reader`.
     */
    case ProjectVersionPublish = 'project.version.publish';

    /**
     * Roll a version back to an earlier manifest, pinning it (§8.8.5).
     *
     * Held higher than publishing, from `project_maintainer` up. Publishing adds
     * something; a rollback **withdraws content that readers are currently
     * being served** and leaves a pin that blocks the next automatic publish
     * until a human clears it. The person who can ship a documentation change is
     * not automatically the person who decides a release should disappear.
     */
    case ProjectVersionRollback = 'project.version.rollback';

    // ----------------------------------------------------------------------- audit
    case AuditRead = 'audit.read';

    // ---------------------------------------------------------------------- tokens
    case TokenMint = 'token.mint';
    case TokenRevoke = 'token.revoke';

    /**
     * A one-line description, for the generated operator table (§12.2).
     *
     * Kept beside the case rather than in the documentation, because a matrix
     * whose descriptions live in another file drifts from the code that
     * enforces it.
     */
    public function describe(): string
    {
        return match ($this) {
            self::InstallationSettingsUpdate => 'Change installation-wide settings.',
            self::InstallationUserManage => 'Create, suspend and delete user accounts.',
            self::InstallationOrganisationCreate => 'Create organisations.',
            self::InstallationIdpManage => 'Configure identity providers. Held apart from the owner role (§8.13.2).',
            self::InstallationAuditExport => 'Export the audit log. Held apart from the owner role (§8.13.2).',
            self::OrganisationView => 'View an organisation and its projects.',
            self::OrganisationUpdate => 'Change organisation settings.',
            self::OrganisationDelete => 'Delete an organisation.',
            self::OrganisationMemberInvite => 'Invite people to an organisation.',
            self::OrganisationMemberRemove => 'Remove members from an organisation.',
            self::OrganisationRoleAssign => 'Assign organisation-scoped roles.',
            self::OrganisationTeamManage => 'Create teams and manage their membership.',
            self::OrganisationRepositoryManage => 'Connect and disconnect source repositories (§8.3).',
            self::OrganisationComponentManage => 'Register components, attach their sources and set the §8.7.7 access ceiling.',
            self::OrganisationDomainManage => 'Add, prove, mount and release custom domains (§8.10).',
            self::OrganisationWebhookManage => 'Register outgoing webhook endpoints, rotate their secrets and replay deliveries (§8.19.4).',
            self::OrganisationCollectionManage => 'Create collections and decide which projects they present (§8.2.5, §8.2.6).',
            self::ProjectView => 'View a project in the dashboard.',
            self::ProjectCreate => 'Create projects within an organisation.',
            self::ProjectUpdate => 'Change project settings other than visibility.',
            self::ProjectDelete => 'Delete a project.',
            self::ProjectRoleAssign => 'Assign project-scoped roles.',
            self::ProjectVisibilityUpdate => 'Change who may read a project (§8.2.10 kill switch).',
            self::ProjectPolicySimulate => 'Prove what any identity may read, with the policy simulator (§8.12.25).',
            self::ProjectInheritanceOverride => 'Opt a project out of organisation role inheritance (§8.2.9).',
            self::ProjectVersionPublish => 'Publish an artifact tree to a project version.',
            self::ProjectVersionRollback => 'Roll a version back to an earlier revision, pinning it (§8.8.5).',
            self::AuditRead => 'Read the audit log.',
            self::TokenMint => 'Mint dashboard API tokens.',
            self::TokenRevoke => 'Revoke dashboard API tokens.',
        };
    }

    /**
     * 🛑 §8.13.6: no API token may ever hold installation-scope administrative
     * capability, validated at mint.
     *
     * Asked of the capability rather than checked against a list at the mint
     * site, so a capability added later is covered by the rule the moment it
     * exists. A list at the call site is a list someone forgets to extend.
     */
    public function isInstallationAdministrative(): bool
    {
        return match ($this) {
            self::InstallationSettingsUpdate,
            self::InstallationUserManage,
            self::InstallationOrganisationCreate,
            self::InstallationIdpManage,
            self::InstallationAuditExport => true,
            default => false,
        };
    }

    /**
     * 🛑 The point in §8.13.1's chain that an exercise of this capability acts
     * **on** — which is what makes §8.13.6's "scoped" token mean something.
     *
     * A token carries a scope (`installation`, `organisation`, `collection`,
     * `project`); a request carries a capability. Comparing the two is how a
     * credential minted for one project is refused on another, and the
     * comparison needs to know what the action's subject is. Derived from the
     * capability rather than declared per route, because a per-route
     * declaration is a thing a new route can omit and still look finished.
     *
     * 🛑 **Exhaustive, with no `default`, on purpose.** A capability added in a
     * later phase without an answer here is a PHPStan failure, not a silent
     * `Scope::Project` that would narrow an organisation-wide action or a
     * silent `Scope::Organisation` that would widen a project one. Compare
     * {@see self::isInstallationAdministrative()}, which may safely default
     * because "not administrative" is the harmless answer; here neither
     * direction is harmless.
     *
     * 🛑 {@see self::ProjectCreate} is **organisation**-scoped despite its
     * `project.` namespace, which is exactly why this is a `match` and not a
     * prefix comparison on the string value. Its subject is the organisation
     * the project will belong to: the project does not exist yet, so a
     * project-scoped token cannot be asked whether it reaches it, and reading
     * the namespace would have let a token scoped to one project create more.
     */
    public function appliesAtScope(): Scope
    {
        return match ($this) {
            self::InstallationSettingsUpdate,
            self::InstallationUserManage,
            self::InstallationOrganisationCreate,
            self::InstallationIdpManage,
            self::InstallationAuditExport => Scope::Installation,

            self::OrganisationView,
            self::OrganisationUpdate,
            self::OrganisationDelete,
            self::OrganisationMemberInvite,
            self::OrganisationMemberRemove,
            self::OrganisationRoleAssign,
            self::OrganisationTeamManage,
            self::OrganisationRepositoryManage,
            self::OrganisationComponentManage,
            self::OrganisationDomainManage,
            self::OrganisationWebhookManage => Scope::Organisation,
            self::OrganisationCollectionManage => Scope::Organisation,

            self::ProjectCreate => Scope::Organisation,

            self::ProjectView,
            self::ProjectUpdate,
            self::ProjectDelete,
            self::ProjectRoleAssign,
            self::ProjectVisibilityUpdate,
            self::ProjectPolicySimulate,
            self::ProjectInheritanceOverride,
            self::ProjectVersionPublish,
            self::ProjectVersionRollback => Scope::Project,

            /*
             * The audit log is organisation-wide and §8.22 has no per-project
             * view of it, so a project-scoped token cannot hold a narrowed
             * version of this: it is refused outright rather than silently
             * answering with the whole organisation's record.
             */
            self::AuditRead => Scope::Organisation,

            /*
             * Minting is an organisation action because a token's scope is
             * chosen at mint (§8.13.6) — a project-scoped token that could mint
             * would be one step from an organisation-scoped one, which is the
             * escalation {@see \App\Auth\ApiTokens::mint()} refuses by capability
             * and this refuses by scope.
             */
            self::TokenMint,
            self::TokenRevoke => Scope::Organisation,
        };
    }
}
