<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Api;

/**
 * The declared shape of every API v3 response (§8.19.1).
 *
 * 🛑 §8.19.1 requires "an OpenAPI document validated in CI against live
 * responses", and the word that does the work is **validated**. A document
 * generated from the responses cannot be validated against them: it agrees by
 * construction, and the drift it exists to catch is invisible. So the contract
 * is declared here, independently, and {@see OpenApi} publishes it while
 * `OpenApiTest` compares it with bodies the real kernel produced.
 *
 * 🛑 **The structural half is NOT declared, deliberately.** Paths, methods,
 * path parameters and the capability each route requires are read from the
 * route table by {@see OpenApi}, because those are facts about the
 * application rather than promises about it — a declared copy would be a
 * second reader that disagrees the first time somebody adds a route, which is
 * the failure shape this phase has found nine times. What a generator cannot
 * know, and what therefore has to be written down, is which resource a route
 * answers with and what that resource's fields are.
 *
 * 🛑 **Null is permitted everywhere and the key set is exact.** That asymmetry
 * is chosen rather than sloppy: a nullable column is a schema question the
 * database already answers, and asserting non-null in a contract test makes
 * the test fail on fixture data rather than on drift — the flake §9.4 warns
 * about. A renamed, added or removed field, or a field whose type changes, is
 * real drift and fails. `id` is the one exception: a resource without a
 * non-empty identifier is not addressable, so it cannot be null.
 */
final class Schema
{
    /** A route that answers 204 with no body at all. */
    public const string NO_BODY = '-';

    /**
     * A response this contract does not describe, each with its reason below.
     *
     * 🛑 A committed ceiling, like `FloorCoverageTest::OWED_CEILING`: it may
     * decrease and CI fails when it increases, because a gate that can be
     * relaxed to make a route pass is not a gate.
     */
    public const string UNDESCRIBED = '?';

    public const int UNDESCRIBED_CEILING = 7;

    /**
     * Suffix marking a field that may be **absent**, not merely null.
     *
     * §8.7.9's `componentVariable.value` is the case that forced it: a
     * private variable's value is never published, so the key is not there at
     * all. An exact key-set comparison has to be able to say that, and the
     * alternative — dropping the field from the contract — would mean the one
     * response that does carry a secret-bearing field is the one nothing
     * checks.
     *
     * 🛑 Absent is not the same as null and the document says so: a marked
     * field is left out of the schema's `required` list, and an unmarked one
     * is in it. A caller may rely on an unmarked key existing.
     */
    public const string OPTIONAL = '?';

    /**
     * Every resource representation, by the {@see Presenter} method that emits
     * it.
     *
     * Keyed by the presenter method name rather than by a prettier noun, so
     * `OpenApiTest` can assert the two sets are equal by reflection — a
     * presenter method with no schema, or a schema with no presenter, is a
     * contract nobody is checking.
     *
     * @var array<string, array<string, string>>
     */
    public const array RESOURCES = [
        'organisation' => [
            'id' => 'string',
            'name' => 'string',
            'slug' => 'string',
            'default_timezone' => 'string',
            'mfa_required' => 'boolean',
            'mfa_required_by_installation' => 'boolean',
            'created_at' => 'string',
        ],
        'project' => [
            'id' => 'string',
            'slug' => 'string',
            'name' => 'string',
            'description' => 'string',
            'visibility' => 'string',
            'merge_policy' => 'string',
            'fork_builds_enabled' => 'boolean',
            'anonymous_build_logs' => 'boolean',
            'versioning_scheme' => 'string',
            // §8.15's reader-chrome settings and §8.6.5's ordering.
            'reader_chrome' => 'object',
            'version_ordering' => 'object',
            // §8.15.4's per-project chrome warning, on the dashboard's own
            // reads only: a health probe does not belong behind every
            // automated listing.
            'chrome' => 'object?',
            'created_at' => 'string',
        ],
        'version' => [
            'id' => 'string',
            'project_id' => 'string',
            'slug' => 'string',
            'kind' => 'string',
            'language' => 'string',
            'active' => 'boolean',
            'listed' => 'boolean',
            'published' => 'boolean',
            'visibility' => 'string',
            'publish_mode' => 'string',
            'pinned' => 'boolean',
            'layout' => 'array?',
            'published_manifest_id' => 'string',
            'created_at' => 'string',
            // §8.6.15's upstream ref and §8.6.x's wipe, on the dashboard's
            // own reads only.
            'ref' => 'array?',
            'wiped_at' => 'string?',
        ],
        'repository' => [
            'id' => 'string',
            'provider' => 'string',
            'provider_host' => 'string',
            'provider_repo_id' => 'string',
            'normalised_url' => 'string',
            'clone_url' => 'string',
            'submodules_enabled' => 'boolean',
            'state' => 'string',
            'webhook_state' => 'string',
            'credential_id' => 'string',
            'created_at' => 'string',
        ],
        'repositoryCredential' => [
            'id' => 'string',
            'name' => 'string',
            'kind' => 'string',
            'provider' => 'string',
            'host' => 'string',
            'state' => 'string',
            'last_used_at' => 'string',
            'created_at' => 'string',
        ],
        'hostedOwner' => [
            'name' => 'string',
        ],
        'hostedRepository' => [
            'provider_repo_id' => 'string',
            'full_name' => 'string',
            'clone_url' => 'string',
            'private' => 'boolean',
            'archived' => 'boolean',
            'default_branch' => 'string',
            'description' => 'string',
        ],
        'webhookSetup' => [
            'repository_id' => 'string',
            'state' => 'string',
            'reason' => 'string',
            'url' => 'string',
            'content_type' => 'string',
            'events' => 'array',
        ],
        'component' => [
            'id' => 'string',
            'key' => 'string',
            'name' => 'string',
            'min_access' => 'string',
            'owner_team_id' => 'string',
            'default_base_url_mode' => 'string',
            'suggested_mount_path' => 'string',
            'state' => 'string',
            'created_at' => 'string',
        ],
        'componentSource' => [
            'id' => 'string',
            'component_id' => 'string',
            'repository_id' => 'string',
            'source_path' => 'string',
            'module' => 'string',
            'priority' => 'integer',
            'path_filters' => 'array',
            'state' => 'string',
            'created_at' => 'string',
        ],
        'componentMount' => [
            'id' => 'string',
            'component_id' => 'string',
            'mount_path' => 'string',
            'is_primary' => 'boolean',
            'is_required' => 'boolean',
            'base_url_mode' => 'string',
            'selector_kind' => 'string',
            'selector_value' => 'string',
            'mirror_fallback' => 'boolean',
            'shadowing_override' => 'boolean',
            'min_access_snapshot' => 'string',
        ],
        'team' => [
            'id' => 'string',
            'name' => 'string',
            'slug' => 'string',
            'created_at' => 'string',
        ],
        'teamMember' => [
            'id' => 'string',
            'team_id' => 'string',
            'user_id' => 'string',
            'name' => 'string',
            'email' => 'string',
            'created_at' => 'string',
        ],
        // §8.2.3, §12.1: a person's role in the organisation or on one of its projects.
        'roleAssignment' => [
            'id' => 'string',
            'user_id' => 'string',
            'name' => 'string',
            'email' => 'string',
            'role' => 'string',
            'scope_type' => 'string',
            'scope_id' => 'string',
            'source' => 'string',
            'expires_at' => 'string',
            'created_at' => 'string',
        ],
        // §8.2.4: an open invitation. Never its code, which is shown once.
        'invitation' => [
            'id' => 'string',
            'email' => 'string',
            'role' => 'string',
            'scope_type' => 'string',
            'scope_id' => 'string',
            'expires_at' => 'string',
            'created_at' => 'string',
        ],
        'componentGrant' => [
            'id' => 'string',
            'component_id' => 'string',
            'team_id' => 'string',
            'capability' => 'string',
            'granted_by' => 'string',
            'created_at' => 'string',
        ],
        'collection' => [
            'id' => 'string',
            'slug' => 'string',
            'name' => 'string',
            'prefix_convention' => 'string',
            'parent_project_id' => 'string',
            'created_at' => 'string',
        ],
        'collectionProject' => [
            'id' => 'string',
            'collection_id' => 'string',
            'project_id' => 'string',
            'alias' => 'string',
            'position' => 'integer',
            'domain_mount_id' => 'string',
        ],
        // RM-373: a revocation of reader sessions, by how many it ended.
        'readerSessionsRevoked' => [
            'sessions_revoked' => 'integer',
        ],
        // RM-408: a build somebody asked for; `build_id` is null until a worker starts it.
        'buildRequest' => [
            'id' => 'string',
            'project_version_id' => 'string',
            'trigger' => 'string',
            'state' => 'string',
            'build_id' => 'string',
            'created_at' => 'string',
        ],
        // RM-366: §8.8.7's held change, decided; `published` says whether it is served now.
        'heldChangeDecision' => [
            'decision' => 'string',
            'published' => 'boolean',
        ],
        'versionManifest' => [
            'id' => 'string',
            'project_version_id' => 'string',
            'revision' => 'integer',
            // Objects, `{schema: …, mounts: …}`, not lists (RM-805, B23-5).
            'mounts' => 'object',
            'nav' => 'object',
            'xref' => 'object',
            'created_at' => 'string',
        ],
        'componentVariable' => [
            'id' => 'string',
            'component_id' => 'string',
            'name' => 'string',
            'public' => 'boolean',
            'has_value' => 'boolean',
            // 🛑 §8.7.9: present only while `public` is true. The marker is
            // what keeps the key set exact without weakening it to a subset
            // check, which would stop noticing a value published by mistake.
            'value' => 'string?',
            'created_at' => 'string',
            'updated_at' => 'string',
        ],
        'redirectRule' => [
            'id' => 'string',
            'project_id' => 'string',
            'position' => 'integer',
            'kind' => 'string',
            'forced' => 'boolean',
            'from_pattern' => 'string',
            'to_target' => 'string',
            'status' => 'integer',
            'enabled' => 'boolean',
            'description' => 'string',
            'created_at' => 'string',
            'updated_at' => 'string',
        ],
        'analyticsReport' => [
            'project_id' => 'string',
            'from' => 'string',
            'to' => 'string',
            'days' => 'integer',
            'analytics_enabled' => 'boolean',
            'broken_link_reports_enabled' => 'boolean',
            'installation_enabled' => 'boolean',
            'k_anonymity' => 'integer',
            'suppressed_queries' => 'integer',
            'traffic' => 'array',
            'pages' => 'array',
            'domains' => 'array',
            'queries' => 'array',
            'agent_queries' => 'array',
            'suppressed_agent_queries' => 'integer',
            'feedback' => 'array',
            'broken_links' => 'array',
        ],
        'auditEvent' => [
            'id' => 'string',
            'occurred_at' => 'string',
            'sequence' => 'integer',
            'chain_key' => 'string',
            'actor_type' => 'string',
            'actor_id' => 'string',
            'action' => 'string',
            'subject_type' => 'string',
            'subject_id' => 'string',
            'reason_code' => 'string',
            'rule_id' => 'string',
            'payload' => 'object',
            'prev_hash' => 'string',
            'hash' => 'string',
        ],
        'brandingToken' => [
            'name' => 'string',
            'type' => 'string',
            'group' => 'string',
            'default' => 'string',
            'dark' => 'string',
            'deepest' => 'string',
            'purpose' => 'string',
            'options' => 'array',
            'minimum' => 'number',
            'maximum' => 'number',
            'max_length' => 'integer',
            'asset_kind' => 'string',
        ],
        'themeRevision' => [
            'id' => 'string',
            'project_id' => 'string',
            'revision_number' => 'integer',
            'state' => 'string',
            'tokens' => 'object',
            'locks' => 'object',
            'chrome' => 'object',
            'email' => 'object',
            'content_hash' => 'string',
            'contrast_verdict' => 'string',
            'contrast_override' => 'boolean',
            'published_at' => 'string',
            'created_at' => 'string',
        ],
        // §8.14.11's asset, by the content hash an asset token names (RM-19).
        'themeAsset' => [
            'id' => 'string',
            'kind' => 'string',
            'label' => 'string',
            'content_hash' => 'string',
            'media_type' => 'string',
            'byte_size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'created_at' => 'string',
            // Answered on upload only: what the sanitiser dropped, and whether
            // the same bytes were already stored.
            'removed' => 'array?',
            'deduplicated' => 'boolean?',
        ],
        // §8.14.6's preview: the `branding` a reader of the version would receive (RM-19).
        'themePreview' => [
            'revision' => 'string',
            'state' => 'string',
            'version' => 'string',
            'branding' => 'object',
        ],
        'binding' => [
            'id' => 'string',
            'project_id' => 'string',
            'type' => 'string',
            'name' => 'string',
            'state' => 'string',
            'shareable' => 'boolean',
            'config' => 'object',
            'has_secrets' => 'boolean',
            'callback_url' => 'string',
            'probe' => 'object',
            'probe_failures' => 'integer',
            'verified_at' => 'string',
            'created_at' => 'string',
            'updated_at' => 'string',
        ],
        'readerPolicy' => [
            'id' => 'string',
            'project_id' => 'string',
            'fail_mode' => 'string',
            'default_effect' => 'string',
            'allow_network_only_access' => 'boolean',
            'policy_generation' => 'integer',
            'created_at' => 'string',
            'updated_at' => 'string',
        ],
        'readerPolicyRule' => [
            'id' => 'string',
            'position' => 'integer',
            'label' => 'string',
            'effect' => 'string',
            'requirement' => 'object',
            'versions' => 'array',
            'languages' => 'array',
            'paths' => 'array',
            'cache_mode' => 'string',
            'listed' => 'boolean',
            'shadow' => 'boolean',
            'grant_ttl_seconds' => 'integer',
            'created_at' => 'string',
        ],
        'shareCredential' => [
            'id' => 'string',
            'project_id' => 'string',
            'binding_id' => 'string',
            'kind' => 'string',
            'label' => 'string',
            'versions' => 'array',
            'paths' => 'array',
            'has_password' => 'boolean',
            'for_agents' => 'boolean',
            'expires_at' => 'string',
            'max_uses' => 'integer',
            'uses' => 'integer',
            'last_used_at' => 'string',
            'revoked_at' => 'string',
            'created_at' => 'string',
        ],
        'groupMapping' => [
            'id' => 'string',
            'binding_id' => 'string',
            'provider_group' => 'string',
            'reader_group' => 'string',
            'role' => 'string',
            'scope' => 'string',
            'organisation_id' => 'string',
        ],
        'headerPolicy' => [
            'id' => 'string',
            'domain_id' => 'string',
            'name' => 'string',
            'value' => 'string',
            'enabled' => 'boolean',
            'emitted_at_edge' => 'boolean',
            'created_at' => 'string',
            'updated_at' => 'string',
        ],
        'automationRule' => [
            'id' => 'string',
            'project_id' => 'string',
            'position' => 'integer',
            'label' => 'string',
            'trigger' => 'string',
            'action' => 'string',
            'ref_kind' => 'string',
            'ref_pattern' => 'string',
            'path_globs' => 'array',
            'commit_message_pattern' => 'string',
            'pr_label' => 'string',
            'enabled' => 'boolean',
            'continue_matching' => 'boolean',
            'last_fired_at' => 'string',
        ],
        'buildSchedule' => [
            'id' => 'string',
            'project_id' => 'string',
            'project_version_id' => 'string',
            'cron_expression' => 'string',
            'timezone' => 'string',
            'enabled' => 'boolean',
            'last_run_at' => 'string',
            'next_run_at' => 'string',
        ],
        'domain' => [
            'id' => 'string',
            'host' => 'string',
            'kind' => 'string',
            'state' => 'string',
            'verification_method' => 'string',
            'verification_token' => 'string',
            'shared_origin' => 'boolean',
            'verified_at' => 'string',
            'last_checked_at' => 'string',
            'failing_since' => 'string',
        ],
        'domainClaim' => [
            'id' => 'string',
            'apex' => 'string',
            'state' => 'string',
            'token' => 'string',
        ],
        'domainMount' => [
            'id' => 'string',
            'domain_id' => 'string',
            'project_id' => 'string',
            'path_prefix' => 'string',
            'mode' => 'string',
            'exposure' => 'string',
            'is_indexable' => 'boolean',
            // A list of version slugs, or null (RM-805, B23-5).
            'version_scope' => 'array',
            'position' => 'integer',
        ],
        'webhookEndpoint' => [
            'id' => 'string',
            'url' => 'string',
            'label' => 'string',
            'events' => 'array',
            'shape' => 'string',
            'project_id' => 'string',
            'state' => 'string',
            'consecutive_failures' => 'integer',
            'secret_rotated_at' => 'string',
            'secret_overlap_until' => 'string',
            'last_delivery_at' => 'string',
            'last_success_at' => 'string',
            'created_at' => 'string',
        ],
        'notificationSubscription' => [
            'id' => 'string',
            'event' => 'string',
            'channel' => 'string',
            'digest' => 'string',
            'project_id' => 'string',
            'created_at' => 'string',
            'updated_at' => 'string',
        ],
        'webhookDelivery' => [
            'id' => 'string',
            'endpoint_id' => 'string',
            'event' => 'string',
            'state' => 'string',
            'attempts' => 'integer',
            'response_status' => 'integer',
            'failure' => 'string',
            'next_attempt_at' => 'string',
            'last_attempt_at' => 'string',
            'delivered_at' => 'string',
            'dead_lettered_at' => 'string',
            'replay_of' => 'string',
            'body' => 'string',
            'created_at' => 'string',
        ],
        'apiToken' => [
            'id' => 'string',
            'name' => 'string',
            'scope' => 'string',
            'scope_id' => 'string',
            'capabilities' => 'array',
            'cidr_allowlist' => 'array',
            'usable' => 'boolean',
            'expires_at' => 'string',
            'last_used_at' => 'string',
            'revoked_at' => 'string',
            'rotated_from' => 'string',
            'created_at' => 'string',
        ],
        /*
         * §8.12.25's answer. No `id`: a simulation is a question asked and
         * answered, not a row, so there is nothing to address later — the
         * audit trail is where it persists (§8.22.5).
         */
        'policySimulation' => [
            'agent' => 'array',
            'summary' => 'string',
            'resolved' => 'boolean',
            'route_rule' => 'string',
            'rejection' => 'string',
            'redirect_to' => 'string',
            'project_slug' => 'string',
            'version_slug' => 'string',
            'language' => 'string',
            'mount_relative_path' => 'string',
            'identity_label' => 'string',
            'identity_groups' => 'array',
            'identity_groups_lapsed' => 'boolean',
            'degraded_binding' => 'string',
            'unsimulatable' => 'array',
            'decision' => 'object',
        ],
        'dns' => [
            'host' => 'string',
            'is_apex' => 'boolean',
            'records' => 'array',
            'alternatives' => 'array',
        ],

        /*
         * §8.23.4's renderer setting: the project's default, the renderers
         * there are, and each reference the published versions serve with
         * its own choice (null inherits) and the renderer that draws it.
         */
        'apiReferenceSettings' => [
            'default_renderer' => 'string',
            'renderers' => 'array',
            'references' => 'array',
        ],

        /*
         * §8.24.17's AI crawler policy: each kind's choice (`inherit`, `allow`
         * or `refuse`), what it comes to, the installation's default and the
         * agents it names; and when DocUp's list was last reviewed.
         */
        'aiCrawlerPolicy' => [
            'kinds' => 'array',
            'reviewed' => 'string',
        ],

        /* §8.24.1: an organisation's agent access, the installation's switches and the endpoint. */
        'agentAccess' => [
            'agent_access' => 'string',
            'installation' => 'object',
            'endpoint' => 'string',
        ],

        /* §8.24.11, §8.24.13: which clients readers may connect, and for how long. */
        'agentClientPolicy' => [
            'client_policy' => 'string',
            'grant_days' => 'integer',
        ],

        /* §8.24.12: the identity provider that may connect applications; null for none. */
        'agentIdentityProvider' => [
            'binding_id' => 'string',
            'active' => 'boolean',
            'choices' => 'array',
        ],

        /* §8.24.11, §8.24.13: a pre-registered client; its secret is in the creating response alone. */
        'agentClient' => [
            'id' => 'string',
            'client_id' => 'string',
            'name' => 'string',
            'redirect_uris' => 'array',
            'confidential' => 'boolean',
            'created_at' => 'string',
        ],

        /* §8.24.11, §8.24.13: a client a reader tried, and the administrators' decision. */
        'agentClientApproval' => [
            'id' => 'string',
            'client_id' => 'string',
            'host' => 'string',
            'name' => 'string',
            'state' => 'string',
            'requested_at' => 'string',
            'decided_at' => 'string',
        ],

        /* §8.24.11, §8.24.13: an agent that can read the organisation now, and for whom. */
        'agentConnection' => [
            'id' => 'string',
            'client' => 'string',
            'host' => 'string',
            'reader' => 'string',
            'binding' => 'string',
            'agreed_by' => 'string',
            'granted_at' => 'string',
            'last_used_at' => 'string',
            'expires_at' => 'string',
        ],

        /* §8.24.14: the hourly rollup, summed over a window. */
        'agentUsage' => [
            'window' => 'object',
            'totals' => 'object',
            'days' => 'array',
            'clients' => 'array',
            'readers' => 'array',
            'projects' => 'array',
            'tools' => 'array',
            'limits' => 'object',
        ],

        /* §8.24.1: a project's exposure, its organisation's access, and whether agents reach it. */
        'agentExposure' => [
            'agent_exposure' => 'string',
            'organisation_access' => 'string',
            'exposed' => 'boolean',
        ],
    ];

    /**
     * 🛑 The write routes that take no body, each with why (RM-831, §8.19.1).
     *
     * Every POST, PUT or PATCH route either validates a body, which
     * {@see RequestFields} declares, or is named here. `OpenApiRequestsTest`
     * fails on a write route that is neither, so a new one cannot be
     * published with its input undescribed.
     *
     * @var array<string, string> route name => why it takes no body
     */
    public const array NO_REQUEST_BODY = [
        'api.v3.builds.cancel' => 'Cancels the build the path names.',
        'api.v3.domain-claims.verify' => 'Checks the DNS record for the claim the path names.',
        'api.v3.domains.verify' => 'Checks the DNS record for the domain the path names.',
        'api.v3.organisation.bindings.probe' => 'Probes the sign-in method the path names, as it is stored.',
        'api.v3.projects.bindings.probe' => 'Probes the sign-in method the path names, as it is stored.',
        'api.v3.versions.builds.store' => 'Builds the version the path names, from what its components select.',
        'api.v3.versions.default' => 'Makes the version the path names the project\'s default.',
        'api.v3.webhook-endpoints.deliveries.replay' => 'Sends the delivery the path names again, as it was.',
        'api.v3.webhook-endpoints.rotate' => 'Makes a new signing secret for the endpoint the path names, and answers it once.',
    ];

    /**
     * Which resource each route answers with, by route name.
     *
     * `name[]` is a list under `data`, `name` is a single one, `-` is 204 and
     * `?` is undescribed with a reason in {@see self::UNDESCRIBED_REASONS}.
     *
     * Keyed by route **name** and not by path, because the name is what the
     * route table already guarantees unique and what `operationId` is built
     * from. `OpenApiTest` asserts both directions against the live route
     * table, so a route added without an entry fails and an entry for a route
     * that no longer exists fails too.
     *
     * @var array<string, string>
     */
    public const array RESPONSES = [
        'api.v3.projects.theme-revisions.index' => 'themeRevision[]',
        'api.v3.projects.theme-revisions.publish' => 'themeRevision',
        'api.v3.projects.theme-revisions.show' => 'themeRevision',
        'api.v3.projects.theme-revisions.store' => 'themeRevision',
        'api.v3.projects.theme-revisions.preview' => 'themePreview',
        'api.v3.projects.theme-assets.index' => 'themeAsset[]',
        'api.v3.projects.theme-assets.store' => 'themeAsset',
        // RM-660: the organisation's rung, in the same shapes.
        'api.v3.organisation.theme-revisions.index' => 'themeRevision[]',
        'api.v3.organisation.theme-revisions.publish' => 'themeRevision',
        'api.v3.organisation.theme-revisions.show' => 'themeRevision',
        'api.v3.organisation.theme-revisions.store' => 'themeRevision',
        'api.v3.organisation.theme-revisions.preview' => 'themePreview',
        'api.v3.organisation.theme-assets.index' => 'themeAsset[]',
        'api.v3.organisation.theme-assets.store' => 'themeAsset',
        'api.v3.audit-events.index' => 'auditEvent[]',
        'api.v3.branding-tokens.index' => 'brandingToken[]',
        'api.v3.projects.analytics.show' => 'analyticsReport',
        'api.v3.projects.analytics.update' => 'analyticsReport',
        'api.v3.projects.ai-crawlers' => 'aiCrawlerPolicy',
        'api.v3.organisation.agent-access' => 'agentAccess',
        'api.v3.organisation.agent-access.update' => 'agentAccess',
        'api.v3.organisation.agent-client-policy' => 'agentClientPolicy',
        'api.v3.organisation.agent-client-policy.update' => 'agentClientPolicy',
        'api.v3.organisation.agent-identity-provider' => 'agentIdentityProvider',
        'api.v3.organisation.agent-identity-provider.update' => 'agentIdentityProvider',
        'api.v3.organisation.agent-clients.index' => 'agentClient[]',
        'api.v3.organisation.agent-clients.store' => 'agentClient',
        'api.v3.organisation.agent-clients.destroy' => '-',
        'api.v3.organisation.agent-approvals.index' => 'agentClientApproval[]',
        'api.v3.organisation.agent-approvals.update' => 'agentClientApproval',
        'api.v3.organisation.agent-connections.index' => 'agentConnection[]',
        'api.v3.organisation.agent-connections.destroy' => '-',
        'api.v3.organisation.agent-usage' => 'agentUsage',
        'api.v3.projects.agent-exposure' => 'agentExposure',
        'api.v3.projects.agent-exposure.update' => 'agentExposure',
        'api.v3.projects.ai-crawlers.update' => 'aiCrawlerPolicy',
        'api.v3.projects.api-references' => 'apiReferenceSettings',
        'api.v3.projects.api-references.reference' => 'apiReferenceSettings',
        'api.v3.projects.api-references.renderer' => 'apiReferenceSettings',
        'api.v3.projects.api-references.try-it-out' => 'apiReferenceSettings',
        'api.v3.projects.bindings.destroy' => '-',
        'api.v3.projects.bindings.group-mappings.destroy' => '-',
        'api.v3.projects.bindings.group-mappings.index' => 'groupMapping[]',
        'api.v3.projects.bindings.group-mappings.store' => 'groupMapping',
        // RM-372: the organisation's own bindings, the project family's shapes.
        'api.v3.organisation.bindings.destroy' => '-',
        'api.v3.organisation.bindings.group-mappings.destroy' => '-',
        'api.v3.organisation.bindings.group-mappings.index' => 'groupMapping[]',
        'api.v3.organisation.bindings.group-mappings.store' => 'groupMapping',
        'api.v3.organisation.bindings.index' => 'binding[]',
        'api.v3.organisation.bindings.probe' => 'binding',
        'api.v3.organisation.bindings.secrets' => 'binding',
        'api.v3.organisation.bindings.show' => 'binding',
        'api.v3.organisation.bindings.store' => 'binding',
        'api.v3.organisation.bindings.test-login' => 'binding',
        'api.v3.organisation.bindings.transition' => 'binding',
        'api.v3.projects.bindings.index' => 'binding[]',
        'api.v3.projects.bindings.probe' => 'binding',
        'api.v3.projects.bindings.secrets' => 'binding',
        'api.v3.projects.bindings.show' => 'binding',
        'api.v3.projects.bindings.store' => 'binding',
        'api.v3.projects.bindings.test-login' => 'binding',
        'api.v3.projects.bindings.transition' => 'binding',
        'api.v3.projects.reader-policy.rules.destroy' => '-',
        'api.v3.projects.reader-policy.rules.index' => 'readerPolicyRule[]',
        'api.v3.projects.reader-policy.rules.store' => 'readerPolicyRule',
        'api.v3.projects.reader-policy.show' => 'readerPolicy',
        'api.v3.projects.reader-policy.store' => 'readerPolicy',
        'api.v3.projects.share-credentials.destroy' => '-',
        'api.v3.projects.share-credentials.index' => 'shareCredential[]',
        'api.v3.projects.share-credentials.store' => 'shareCredential',
        'api.v3.automation-rules.destroy' => '-',
        'api.v3.automation-rules.index' => 'automationRule[]',
        'api.v3.automation-rules.show' => 'automationRule',
        'api.v3.automation-rules.store' => 'automationRule',
        'api.v3.automation-rules.update' => 'automationRule',
        'api.v3.builds.cancel' => '?',
        'api.v3.builds.log' => '?',
        'api.v3.builds.show' => '?',
        'api.v3.collections.destroy' => '-',
        'api.v3.collections.index' => 'collection[]',
        'api.v3.collections.projects.destroy' => '-',
        'api.v3.collections.projects.index' => 'collectionProject[]',
        'api.v3.collections.projects.store' => 'collectionProject',
        'api.v3.collections.show' => 'collection',
        'api.v3.collections.store' => 'collection',
        'api.v3.collections.update' => 'collection',
        'api.v3.components.destroy' => '-',
        'api.v3.components.grants.destroy' => '-',
        'api.v3.components.grants.index' => 'componentGrant[]',
        'api.v3.components.grants.store' => 'componentGrant',
        'api.v3.components.index' => 'component[]',
        'api.v3.components.min-access' => 'component',
        'api.v3.components.show' => 'component',
        'api.v3.components.sources.destroy' => '-',
        'api.v3.components.sources.index' => 'componentSource[]',
        'api.v3.components.sources.store' => 'componentSource',
        'api.v3.components.store' => 'component',
        'api.v3.components.update' => 'component',
        'api.v3.components.variables.destroy' => '-',
        'api.v3.components.variables.index' => 'componentVariable[]',
        'api.v3.components.variables.update' => 'componentVariable',
        'api.v3.discovery' => '?',
        'api.v3.openapi' => '?',
        'api.v3.domain-claims.index' => 'domainClaim[]',
        'api.v3.domain-claims.store' => 'domainClaim',
        'api.v3.domain-claims.verify' => 'domainClaim',
        'api.v3.domains.destroy' => '-',
        'api.v3.domains.header-policies.destroy' => '-',
        'api.v3.domains.header-policies.index' => 'headerPolicy[]',
        'api.v3.domains.header-policies.update' => 'headerPolicy',
        'api.v3.domains.index' => 'domain[]',
        'api.v3.domains.mounts.destroy' => '-',
        'api.v3.domains.mounts.index' => 'domainMount[]',
        'api.v3.domains.mounts.store' => 'domainMount',
        'api.v3.domains.show' => 'domain',
        'api.v3.domains.store' => 'domain',
        'api.v3.domains.verify' => 'domain',
        'api.v3.mounts.destroy' => '-',
        'api.v3.mounts.index' => 'componentMount[]',
        'api.v3.mounts.store' => 'componentMount',
        'api.v3.organisation.show' => 'organisation',
        'api.v3.organisation.update' => 'organisation',
        'api.v3.organisations.projects.index' => 'project[]',
        'api.v3.organisations.projects.show' => 'project',
        'api.v3.organisations.projects.versions.index' => 'version[]',
        'api.v3.organisations.store' => 'organisation',
        'api.v3.projects.destroy' => '-',
        'api.v3.projects.index' => 'project[]',
        'api.v3.projects.policy-simulations.store' => 'policySimulation',
        'api.v3.projects.redirects.destroy' => '-',
        'api.v3.projects.redirects.index' => 'redirectRule[]',
        'api.v3.projects.redirects.show' => 'redirectRule',
        'api.v3.projects.redirects.store' => 'redirectRule',
        'api.v3.projects.redirects.update' => 'redirectRule',
        'api.v3.projects.show' => 'project',
        'api.v3.projects.store' => 'project',
        'api.v3.projects.update' => 'project',
        'api.v3.projects.visibility' => 'project',
        'api.v3.repositories.destroy' => '-',
        'api.v3.repositories.index' => 'repository[]',
        'api.v3.repositories.show' => 'repository',
        'api.v3.repositories.store' => 'repository',
        'api.v3.repositories.webhook.store' => 'webhookSetup',
        'api.v3.repository-credentials.destroy' => '-',
        'api.v3.repository-credentials.index' => 'repositoryCredential[]',
        'api.v3.repository-credentials.owners.index' => 'hostedOwner[]',
        'api.v3.repository-credentials.repositories.index' => 'hostedRepository[]',
        'api.v3.repository-credentials.store' => 'repositoryCredential',
        'api.v3.schedules.destroy' => '-',
        'api.v3.schedules.index' => 'buildSchedule[]',
        'api.v3.schedules.show' => 'buildSchedule',
        'api.v3.schedules.store' => 'buildSchedule',
        'api.v3.schedules.update' => 'buildSchedule',
        'api.v3.search' => '?',
        'api.v3.teams.destroy' => '-',
        'api.v3.teams.index' => 'team[]',
        'api.v3.teams.members.destroy' => '-',
        'api.v3.teams.members.index' => 'teamMember[]',
        'api.v3.teams.members.store' => 'teamMember',
        'api.v3.teams.show' => 'team',
        'api.v3.teams.store' => 'team',
        'api.v3.role-assignments.index' => 'roleAssignment[]',
        'api.v3.role-assignments.store' => 'roleAssignment',
        'api.v3.role-assignments.destroy' => '-',
        'api.v3.invitations.index' => 'invitation[]',
        'api.v3.invitations.store' => 'invitation',
        'api.v3.invitations.destroy' => '-',
        'api.v3.teams.update' => 'team',
        'api.v3.tokens.destroy' => '-',
        'api.v3.tokens.index' => 'apiToken[]',
        'api.v3.tokens.rotate' => 'apiToken',
        'api.v3.tokens.show' => 'apiToken',
        'api.v3.tokens.store' => 'apiToken',
        'api.v3.versions.destroy' => '-',
        'api.v3.projects.reader-sessions.revoke' => 'readerSessionsRevoked',
        'api.v3.reader-identities.sessions.revoke' => 'readerSessionsRevoked',
        'api.v3.versions.held-change' => 'heldChangeDecision',
        'api.v3.versions.builds.store' => 'buildRequest',
        'api.v3.versions.index' => 'version[]',
        'api.v3.versions.manifests.index' => 'versionManifest[]',
        'api.v3.versions.manifests.show' => 'versionManifest',
        'api.v3.versions.rollback' => 'version',
        'api.v3.versions.show' => 'version',
        'api.v3.versions.store' => 'version',
        'api.v3.versions.unpin' => 'version',
        'api.v3.versions.update' => 'version',
        'api.v3.versions.uploads.store' => '?',
        'api.v3.versions.visibility' => 'version',
        'api.v3.versions.default' => 'version',
        'api.v3.webhook-endpoints.deliveries.index' => 'webhookDelivery[]',
        'api.v3.webhook-endpoints.deliveries.replay' => 'webhookDelivery',
        'api.v3.webhook-endpoints.deliveries.show' => 'webhookDelivery',
        'api.v3.webhook-endpoints.destroy' => '-',
        'api.v3.notification-subscriptions.destroy' => self::NO_BODY,
        'api.v3.notification-subscriptions.index' => 'notificationSubscription[]',
        'api.v3.notification-subscriptions.store' => 'notificationSubscription',
        'api.v3.webhook-endpoints.index' => 'webhookEndpoint[]',
        'api.v3.webhook-endpoints.rotate' => 'webhookEndpoint',
        'api.v3.webhook-endpoints.show' => 'webhookEndpoint',
        'api.v3.webhook-endpoints.store' => 'webhookEndpoint',
        'api.v3.webhook-endpoints.update' => 'webhookEndpoint',
    ];

    /**
     * Why a response is undescribed, so the ceiling is readable rather than a
     * number.
     *
     * @var array<string, string>
     */
    public const array UNDESCRIBED_REASONS = [
        'api.v3.discovery' => 'publishes the installation and the credential, not a resource',
        'api.v3.openapi' => 'is this document; describing itself inside itself buys nothing',
        'api.v3.builds.show' => "§8.5.22's build state has no Presenter method; builds are not a §8.19.1 family",
        'api.v3.builds.log' => "§8.5.22's log is a text document with caps, not a resource",
        'api.v3.builds.cancel' => "§8.5.23 answers with the cancellation's effect",
        'api.v3.search' => "§8.16.10's hits are a result set, not a resource",
        'api.v3.versions.uploads.store' => '§8.19.6 answers with the build the upload created',
    ];

    /**
     * Top-level members a response carries **besides** `data`.
     *
     * 🛑 Declared rather than tolerated. Several endpoints publish the rules
     * they enforce — §8.10.22's permitted header names, §8.11.2's kinds and
     * caps, §8.19.2's mintable capability set — because a client that cannot
     * ask discovers them one 422 at a time. Those members are part of the
     * contract, so an endpoint that stopped publishing one would be a silent
     * breaking change, and `OpenApiTest` asserts the whole top-level key set.
     *
     * @var array<string, list<string>>
     */
    public const array EXTRAS = [
        'api.v3.tokens.index' => ['capabilities', 'mintable', 'scopes', 'limits'],
        'api.v3.tokens.store' => ['token'],
        // §8.2.4: the acceptance link, which holds the code, returned once.
        'api.v3.invitations.store' => ['url'],
        // §8.12.19: the provider URL a person opens to finish the test login.
        'api.v3.projects.bindings.test-login' => ['test_login'],
        'api.v3.organisation.bindings.test-login' => ['test_login'],
        // §8.22.1: the cursor for the next page of the chain.
        'api.v3.audit-events.index' => ['next_after'],
        // §8.12.14: the share credential's secret, answered once.
        'api.v3.projects.share-credentials.store' => ['secret'],
        // §8.24.11: a confidential client's secret, answered once; null for a public one.
        'api.v3.organisation.agent-clients.store' => ['secret'],
        'api.v3.tokens.rotate' => ['token'],
        // §8.3.7's paging, and how many entries were not trusted.
        'api.v3.repository-credentials.repositories.index' => ['next_cursor', 'left_out'],
        // §8.3.6's signing secret: null unless somebody has to paste it.
        'api.v3.repositories.webhook.store' => ['secret'],
        /*
         * 🛑 The signing secret and its note, and the pair is deliberate: the
         * secret is answered **once**, so the note beside it is what tells an
         * integrator that re-reading the endpoint will not return it. Declared
         * here rather than tolerated, because an envelope key carrying a
         * secret is the last one that should be invisible to the contract.
         */
        'api.v3.webhook-endpoints.store' => ['secret', 'secret_note'],
        'api.v3.webhook-endpoints.rotate' => ['secret', 'secret_note'],
        /*
         * §8.10.8's instructions, beside the domain rather than inside it: an
         * operator needs the record to publish before the domain is anything,
         * and the `dns` block is a declared resource of its own, which the
         * contract walk validates like any other.
         */
        'api.v3.domains.store' => ['dns'],
        'api.v3.domains.show' => ['dns'],
        /*
         * The vocabulary listings: a value set the API itself defines, beside
         * the rows, so a client offers the operator the choices this
         * installation actually accepts rather than a copy that drifts. The
         * same device as `tokens.index`'s `capabilities` above.
         */
        /*
         * §8.6.4's ordering facts, which a client needs to render a version
         * flyout the same way the resolver reads it: the comparator and the
         * two channel slugs. Beside the rows because they are the project's
         * properties, not each version's.
         */
        'api.v3.organisations.projects.versions.index' => ['meta'],
        'api.v3.projects.visibility' => ['locked_components'],
        'api.v3.versions.visibility' => ['locked_components'],
        'api.v3.collections.index' => ['prefix_conventions'],
        'api.v3.components.grants.index' => ['capabilities', 'owner_team_id'],
        'api.v3.automation-rules.index' => ['actions_by_trigger', 'ref_kinds'],
        'api.v3.webhook-endpoints.index' => ['events'],
        /*
         * §8.18.4's preference centre needs three vocabularies before it can
         * offer a choice: the catalogue, the channels and the cadences. Beside
         * the rows for `tokens.index`'s reason — a client that shipped its own
         * copy would offer this installation's operators an event it does not
         * have, or omit one it does.
         */
        'api.v3.notification-subscriptions.index' => ['events', 'channels', 'cadences'],
        'api.v3.webhook-endpoints.deliveries.index' => ['limit'],
        'api.v3.components.variables.index' => ['limits'],
        'api.v3.domains.header-policies.index' => ['permitted_names', 'limits', 'emitted_at_edge'],
        'api.v3.projects.redirects.index' => ['kinds', 'statuses', 'limits'],
    ];

    /** The resource a route answers with, without the list marker, or null. */
    public static function resourceOf(string $route): ?string
    {
        $declared = self::RESPONSES[$route] ?? null;

        if ($declared === null || $declared === self::NO_BODY || $declared === self::UNDESCRIBED) {
            return null;
        }

        return str_ends_with($declared, '[]') ? substr($declared, 0, -2) : $declared;
    }

    /** Whether a route answers with a list rather than one resource. */
    public static function isCollection(string $route): bool
    {
        return str_ends_with(self::RESPONSES[$route] ?? '', '[]');
    }

    /**
     * Every way a value fails to be the declared resource, or an empty list.
     *
     * Returns reasons rather than a boolean so a failing contract test names
     * the field, which is the difference between a five-minute fix and a
     * bisect.
     *
     * @return list<string>
     */
    public static function violations(string $resource, mixed $value): array
    {
        $declared = self::RESOURCES[$resource] ?? null;

        if ($declared === null) {
            return ['no schema is declared for ['.$resource.']'];
        }

        if (! is_array($value)) {
            return [$resource.': the body is '.get_debug_type($value).' rather than an object'];
        }

        $reasons = [];

        $actual = array_values(array_filter(array_keys($value), 'is_string'));
        $missing = array_values(array_diff(self::requiredFieldsOf($resource), $actual));
        $surplus = array_values(array_diff($actual, array_keys($declared)));

        if ($missing !== []) {
            $reasons[] = $resource.': the response is missing ['.implode(', ', $missing).']';
        }

        if ($surplus !== []) {
            $reasons[] = $resource.': the response carries undeclared ['.implode(', ', $surplus).']';
        }

        foreach ($declared as $field => $type) {
            if (! array_key_exists($field, $value) || $value[$field] === null) {
                continue;
            }

            $holds = match (self::typeOf($type)) {
                'string' => is_string($value[$field]),
                'integer' => is_int($value[$field]),
                'boolean' => is_bool($value[$field]),
                /*
                 * 🛑 A list and an object told apart, as JSON tells them
                 * apart. Both were `is_array()`, so a field declared array
                 * and answered as an object, or declared string and answered
                 * as a list, passed this check (RM-805, B23-5). An empty
                 * array is both, as PHP decodes `[]` and `{}` alike.
                 */
                'array' => is_array($value[$field]) && array_is_list($value[$field]),
                'object' => is_array($value[$field]) && ($value[$field] === [] || ! array_is_list($value[$field])),
                // JSON has one number type; PHP decodes a whole one as int.
                'number' => is_int($value[$field]) || is_float($value[$field]),
                default => true,
            };

            if (! $holds) {
                $reasons[] = $resource.'.'.$field.': declared '.self::typeOf($type)
                    .', answered '.get_debug_type($value[$field]);
            }
        }

        if (array_key_exists('id', $declared)
            && (! isset($value['id']) || ! is_string($value['id']) || $value['id'] === '')) {
            $reasons[] = $resource.'.id: a resource with no identifier is not addressable';
        }

        return $reasons;
    }

    /**
     * The fields of a resource a caller may rely on existing.
     *
     * Published as the schema's `required` list, so the document and
     * {@see self::violations()} read the same declaration rather than two
     * copies of it.
     *
     * @return list<string>
     */
    public static function requiredFieldsOf(string $resource): array
    {
        $required = [];

        foreach (self::RESOURCES[$resource] ?? [] as $field => $type) {
            if (! str_ends_with($type, self::OPTIONAL)) {
                $required[] = $field;
            }
        }

        return $required;
    }

    /** The declared type, with the optional marker removed. */
    public static function typeOf(string $declared): string
    {
        return str_ends_with($declared, self::OPTIONAL)
            ? substr($declared, 0, -strlen(self::OPTIONAL))
            : $declared;
    }
}
