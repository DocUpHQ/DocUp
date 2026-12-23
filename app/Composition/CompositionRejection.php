<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition;

/**
 * Why a composition write was refused, as a stable identifier.
 *
 * 🛑 §8.1.11 public contract, like every other rejection enum in this
 * repository: these values reach the audit log, the dashboard and an
 * operator's tooling, so renaming one breaks something outside it.
 *
 * 🛑 **Every value here is a refusal, never a warning.** §8.7.7 is
 * categorical — "Mounting a component whose ceiling is stricter than the
 * target version's effective visibility MUST be **refused, not warned**" —
 * and the reason is in the same sentence: without it "any project admin in
 * the organisation can mount any component onto a public project — a
 * declassification primitive in a product whose headline feature is
 * per-project authentication". A warning is a refusal somebody clicked past.
 */
enum CompositionRejection: string
{
    /**
     * 🛑 §8.7.7's ceiling. The component is more confidential than the
     * version it was about to be published on.
     */
    case CeilingExceeded = 'composition.min_access_ceiling_exceeded';

    /** 🛑 §8.7.8: mounting a component the mounting team does not own. */
    case GrantMissing = 'composition.grant_missing';

    /** §8.7.3: `UNIQUE (project_version_id, component_id)`. */
    case ComponentAlreadyMounted = 'composition.component_already_mounted';

    /** §8.7.3: `UNIQUE (project_version_id, mount_path_hash)`. */
    case MountPathTaken = 'composition.mount_path_taken';

    /** §8.7.3: at most one primary mount per project version. */
    case PrimaryMountExists = 'composition.primary_mount_exists';

    /**
     * §8.7.3: "the two halves the index cannot enforce — that **at least
     * one** exists, and that it sits at `mount_path=''`".
     */
    case PrimaryMountMissing = 'composition.primary_mount_missing';
    case PrimaryMountNotAtRoot = 'composition.primary_mount_not_at_root';

    /**
     * 🛑 **Retired, and kept because it was once emitted.**
     *
     * It refused every second mount until §8.7.6's nav splicing, §8.7.14's
     * collision policy and §8.7.15's shadowing refusal existed together. Nothing
     * produces it any more, and {@see self::MountPathShadows} is the narrow refusal
     * that replaced it.
     *
     * The case stays because §8.1.11 makes these values public contract:
     * an operator's alert rule or an audit export may still carry it, and
     * a value that cannot be looked up is worse than one that resolves to
     * "this no longer happens, and here is what does".
     */
    case MultipleMountsNotYetSupported = 'composition.multiple_mounts_not_yet_supported';

    /** §8.7.15, which P14 implements in full with its override redirects. */
    case MountPathShadows = 'composition.mount_path_shadows';

    /**
     * 🛑 §8.7.14: "Output path collisions MUST fail the build by default,
     * naming **both** contributing sources and the exact path."
     *
     * The detail carries all three, because a bare identifier would send an
     * operator through every mounted repository looking for the other half.
     */
    case PathCollision = 'composition.path_collision';

    /**
     * §8.7.14's refused tie: `priority_wins` with two equal priorities.
     *
     * Refused rather than broken arbitrarily, because an author who set a
     * precedence strategy believed they had expressed an order.
     */
    case CollisionPriorityTie = 'composition.collision_priority_tie';

    /**
     * 🛑 §8.7.20: "New publications MUST fail closed when a required mount
     * cannot resolve."
     */
    case RequiredMountUnresolved = 'composition.required_mount_unresolved';

    /**
     * §8.7.6: "an unresolvable include on a required mount fails the
     * publish."
     */
    case NavIncludeUnresolvable = 'composition.nav_include_unresolvable';

    /**
     * §8.8.7's gate: a release-kind version whose composition has drifted
     * and whose drift event nobody has approved.
     */
    case DriftApprovalRequired = 'composition.drift_approval_required';

    /**
     * 🛑 §8.7.12: a project set to `single_pass` whose toolchain DocUp
     * cannot write the source list for.
     *
     * Refused rather than fallen back to `mount`, because a silent
     * fallback means a project serving the other mode's 404 chain,
     * cross-reference mechanism and failure domain — the ambiguity §8.7.13
     * calls "the single largest specification risk in the composition
     * area".
     */
    case SinglePassUnsupportedToolchain = 'composition.single_pass_unsupported_toolchain';

    /**
     * §8.4.5 makes `html/index.html` mandatory and Antora writes no site
     * root without `site.start_page`, which only the primary component
     * (§8.7.3) is entitled to name.
     */
    case SinglePassStartPageMissing = 'composition.single_pass_start_page_missing';

    /** §8.7.12: a `single_pass` version with nothing mounted to compose. */
    case SinglePassNoSources = 'composition.single_pass_no_sources';

    /** A mount path that is not a canonical, slash-free-at-the-edges prefix. */
    case MountPathNotCanonical = 'composition.mount_path_not_canonical';

    /** §8.7.1: `UNIQUE (organisation_id, key)`. */
    case ComponentKeyTaken = 'composition.component_key_taken';

    /** §10.2: one source per (repository, path, module), already another component's (RM-582). */
    case SourceTaken = 'composition.source_taken';

    /**
     * §8.19.1: a key that cannot be addressed by itself: shaped like a UUID,
     * which the API tries first, so it named another component, or holding
     * a slash, which a path cannot carry (RM-781, B34-9).
     */
    case ComponentKeyUnaddressable = 'composition.component_key_unaddressable';

    /**
     * §8.7.7's loosening: "Loosening a ceiling MUST be a separate audited
     * action that re-validates every existing mount and unpublishes any
     * version it would declassify."
     *
     * This is the refusal for the other direction — TIGHTENING a ceiling
     * past a version that is already published on it, which would
     * retroactively make a live mount invalid.
     */
    case CeilingTighteningWouldOrphanMounts = 'composition.ceiling_tightening_would_orphan_mounts';

    /**
     * 🛑 **Retired, and kept because it was once emitted.**
     *
     * It refused a grant on an organisation-owned component, on the reading that
     * every project admin could already mount one. That reading was the defect
     * (B-03): §8.7.8 says "Mounting is
     * not implicitly organisation-wide", so a component no team owns now
     * needs a grant like any other, and {@see ComponentGrants::grant()}
     * stores the row instead of refusing it.
     *
     * The case stays for the reason {@see self::MultipleMountsNotYetSupported}
     * does: §8.1.11 makes these values public contract, and an alert rule or
     * an audit export may still carry it.
     */
    case GrantPointless = 'composition.grant_pointless';

    /** The grantee already owns the component; owning is the permission. */
    case GrantToOwningTeam = 'composition.grant_to_owning_team';

    /** Reported from the unique index, never from a prior SELECT. */
    case GrantExists = 'composition.grant_exists';

    /** No such team in this organisation. */
    case GrantTeamUnknown = 'composition.grant_team_unknown';

    /**
     * The verb is not one `component_grants.capability` can hold.
     *
     * §10's schema names `mount` and `admin`; the shipped column is
     * `enum('mount')`, narrowed deliberately so that widening it is a
     * migration rather than a reinterpretation. The endpoint publishes the
     * permitted set with the refusal, so §8.19.1's OpenAPI document and the
     * column cannot disagree.
     */
    case GrantCapabilityUnknown = 'composition.grant_capability_unknown';

    /**
     * 🛑 An upload would write a component another project mounts, and the
     * uploader may not write it (§8.7.8, RM-211). A grant lets a project
     * mount a component, which is to read it; the build would reach every
     * other project that selects from the component's builds.
     */
    case UploadIntoSharedComponent = 'composition.upload_into_shared_component';

    /**
     * 🛑 §12.3: a mount change re-scopes reader policy path rules that the
     * caller did not re-confirm (C-19). Path rules are relative to a mount,
     * so attaching a component where a rule points, or detaching one a rule
     * points into, changes what the rule protects without anybody touching
     * the rule. The message lists the rule ids to re-confirm.
     */
    case PathRulesNeedReconfirmation = 'composition.path_rules_need_reconfirmation';

    /** The identifier §8.5.15 spells, which the case's value already is. */
    public function identifier(): string
    {
        return $this->value;
    }
}
