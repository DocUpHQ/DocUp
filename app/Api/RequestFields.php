<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Api;

/**
 * 🛑 Generated: what each `api/v3` route takes, read from its own validation
 * rules by `Tests\Support\ApiRequestRules` (RM-831, §8.19.1).
 *
 * Do not edit by hand. `OpenApiRequestsTest` fails when this differs from
 * the rules, and its docblock says how to regenerate it.
 */
final class RequestFields
{
    /** @var array<string, array<string, array<string, mixed>>> route name => field => declaration */
    public const array FIELDS = [
        'api.v3.audit-events.index' => [
            'after' => ['type' => 'integer'],
            'from' => ['format' => 'date', 'type' => 'string'],
            'limit' => ['type' => 'integer'],
            'to' => ['format' => 'date', 'type' => 'string'],
        ],
        'api.v3.automation-rules.store' => [
            'action' => ['type' => 'string'],
            'commit_message_pattern' => ['nullable' => true, 'type' => 'string'],
            'continue_matching' => ['type' => 'boolean'],
            'enabled' => ['type' => 'boolean'],
            'label' => ['type' => 'string'],
            'path_globs' => [
                'nullable' => true,
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'position' => ['type' => 'integer'],
            'pr_label' => ['nullable' => true, 'type' => 'string'],
            'ref_kind' => ['type' => 'string'],
            'ref_pattern' => ['nullable' => true, 'type' => 'string'],
            'trigger' => ['type' => 'string'],
        ],
        'api.v3.automation-rules.update' => [
            'action' => ['type' => 'string'],
            'commit_message_pattern' => ['nullable' => true, 'type' => 'string'],
            'continue_matching' => ['type' => 'boolean'],
            'enabled' => ['type' => 'boolean'],
            'label' => ['type' => 'string'],
            'path_globs' => [
                'nullable' => true,
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'position' => ['type' => 'integer'],
            'pr_label' => ['nullable' => true, 'type' => 'string'],
            'ref_kind' => ['type' => 'string'],
            'ref_pattern' => ['nullable' => true, 'type' => 'string'],
            'trigger' => ['type' => 'string'],
        ],
        'api.v3.builds.log' => [
            'from' => [],
        ],
        'api.v3.collections.projects.store' => [
            'alias' => ['required' => true, 'type' => 'string'],
            'mount_exposure' => ['type' => 'string'],
            'position' => ['type' => 'integer'],
            'project' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.collections.store' => [
            'name' => ['required' => true, 'type' => 'string'],
            'parent_project' => ['nullable' => true, 'type' => 'string'],
            'prefix_convention' => ['type' => 'string'],
            'slug' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.collections.update' => [
            'prefix_convention' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.components.grants.store' => [
            'capability' => ['type' => 'string'],
            'team_id' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.components.min-access' => [
            'min_access' => ['enum' => ['public', 'authenticated', 'members', 'restricted'], 'required' => true, 'type' => 'string'],
        ],
        'api.v3.components.sources.store' => [
            'module' => ['type' => 'string'],
            'path_filters' => [
                'nullable' => true,
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'repository' => ['required' => true, 'type' => 'string'],
            'source_path' => ['type' => 'string'],
        ],
        'api.v3.components.store' => [
            'default_base_url_mode' => ['enum' => ['relative', 'injected'], 'type' => 'string'],
            'key' => ['required' => true, 'type' => 'string'],
            'min_access' => ['enum' => ['public', 'authenticated', 'members', 'restricted'], 'type' => 'string'],
            'name' => ['required' => true, 'type' => 'string'],
            'owner_team' => ['nullable' => true, 'type' => 'string'],
        ],
        'api.v3.components.update' => [
            'default_base_url_mode' => ['enum' => ['relative', 'injected'], 'type' => 'string'],
            'name' => ['type' => 'string'],
            'owner_team' => ['nullable' => true, 'type' => 'string'],
        ],
        'api.v3.components.variables.update' => [
            'public' => ['required' => true, 'type' => 'boolean'],
            'value' => ['nullable' => true, 'type' => 'string'],
        ],
        'api.v3.domain-claims.store' => [
            'apex' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.domains.header-policies.update' => [
            'enabled' => ['type' => 'boolean'],
            'value' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.domains.mounts.store' => [
            'exposure' => ['type' => 'string'],
            'path_prefix' => ['type' => 'string'],
            'project' => ['required' => true, 'type' => 'string'],
            'redirect' => ['type' => 'boolean'],
            'version_scope' => [
                'nullable' => true,
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
        ],
        'api.v3.domains.store' => [
            'host' => ['required' => true, 'type' => 'string'],
            'kind' => ['enum' => ['custom', 'apex'], 'type' => 'string'],
        ],
        'api.v3.invitations.store' => [
            'email' => ['format' => 'email', 'required' => true, 'type' => 'string'],
            'project' => ['nullable' => true, 'type' => 'string'],
            'role' => ['enum' => ['org_admin', 'org_member', 'org_auditor', 'project_admin', 'project_maintainer', 'project_writer', 'project_reader'], 'required' => true, 'type' => 'string'],
        ],
        'api.v3.mounts.destroy' => [
            'confirm_path_rules' => [
                'type' => 'array',
                'items' => ['format' => 'uuid', 'type' => 'string'],
            ],
        ],
        'api.v3.mounts.store' => [
            'base_url_mode' => ['enum' => ['relative', 'injected'], 'nullable' => true, 'type' => 'string'],
            'component' => ['required' => true, 'type' => 'string'],
            'confirm_path_rules' => [
                'type' => 'array',
                'items' => ['format' => 'uuid', 'type' => 'string'],
            ],
            'is_primary' => ['type' => 'boolean'],
            'is_required' => ['type' => 'boolean'],
            'mirror_fallback' => ['enum' => ['newest_semver_lte', 'newest', 'fail'], 'nullable' => true, 'type' => 'string'],
            'mount_path' => ['type' => 'string'],
            'selector_kind' => ['enum' => ['latest_success', 'pinned_build', 'pinned_ref', 'pinned_commit', 'track_branch', 'track_tag_pattern', 'track_semver_range', 'latest_release', 'mirror_label'], 'type' => 'string'],
            'selector_value' => ['nullable' => true, 'type' => 'string'],
            'shadowing_override' => ['type' => 'boolean'],
        ],
        'api.v3.notification-subscriptions.store' => [
            'channel' => ['enum' => ['mail', 'webhook', 'log'], 'required' => true, 'type' => 'string'],
            'digest' => ['enum' => ['immediate', 'daily', 'weekly'], 'type' => 'string'],
            'event' => ['nullable' => true, 'required' => true, 'type' => 'string'],
            'project_id' => ['nullable' => true, 'type' => 'string'],
        ],
        'api.v3.organisation.agent-access.update' => [
            'agent_access' => ['enum' => ['off', 'opt_in', 'opt_out'], 'required' => true, 'type' => 'string'],
        ],
        'api.v3.organisation.agent-approvals.update' => [
            'decision' => ['enum' => ['approve', 'refuse'], 'required' => true, 'type' => 'string'],
        ],
        'api.v3.organisation.agent-client-policy.update' => [
            'client_policy' => ['enum' => ['approved', 'any'], 'required' => true, 'type' => 'string'],
            'grant_days' => ['type' => 'integer'],
        ],
        'api.v3.organisation.agent-clients.store' => [
            'confidential' => ['type' => 'boolean'],
            'name' => ['required' => true, 'type' => 'string'],
            'redirect_uris' => [
                'required' => true,
                'type' => 'array',
                'items' => ['required' => true, 'type' => 'string'],
            ],
        ],
        'api.v3.organisation.agent-identity-provider.update' => [
            'binding_id' => ['format' => 'uuid', 'nullable' => true, 'required' => true],
        ],
        'api.v3.organisation.agent-usage' => [
            'days' => ['type' => 'integer'],
        ],
        'api.v3.organisation.bindings.group-mappings.store' => [
            'provider_group' => ['required' => true, 'type' => 'string'],
            'reader_group' => ['type' => 'string'],
            'role' => ['type' => 'string'],
            'scope' => ['enum' => ['installation', 'organisation', 'collection', 'project'], 'type' => 'string'],
            'scope_id' => ['format' => 'uuid', 'nullable' => true],
        ],
        'api.v3.organisation.bindings.secrets' => [
            'secrets' => [
                'required' => true,
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
        ],
        'api.v3.organisation.bindings.store' => [
            'config' => ['type' => 'array'],
            'name' => ['required' => true, 'type' => 'string'],
            'secrets' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'type' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.organisation.bindings.test-login' => [
            'address' => ['format' => 'ip', 'nullable' => true],
            'credential' => ['nullable' => true, 'type' => 'string'],
            'host' => ['nullable' => true, 'type' => 'string'],
            'password' => ['nullable' => true, 'type' => 'string'],
        ],
        'api.v3.organisation.bindings.transition' => [
            'state' => ['enum' => ['draft', 'verifying', 'active', 'degraded', 'disabled'], 'required' => true, 'type' => 'string'],
        ],
        'api.v3.organisation.theme-assets.store' => [
            'file' => ['required' => true, 'type' => 'file'],
            'kind' => ['enum' => ['logo', 'favicon', 'social_card', 'font'], 'required' => true, 'type' => 'string'],
            'label' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.organisation.theme-revisions.publish' => [
            'override_contrast' => ['type' => 'boolean'],
            'reason' => ['type' => 'string'],
        ],
        'api.v3.organisation.theme-revisions.store' => [
            'chrome' => ['type' => 'array'],
            'email' => ['type' => 'array'],
            'locks' => ['type' => 'array'],
            'tokens' => ['required' => true, 'type' => 'array'],
        ],
        'api.v3.organisation.update' => [
            'default_timezone' => ['type' => 'string'],
            'mfa_required' => ['type' => 'boolean'],
            'name' => ['type' => 'string'],
        ],
        'api.v3.organisations.projects.versions.index' => [
            'include' => [],
        ],
        'api.v3.organisations.store' => [
            'default_timezone' => ['type' => 'string'],
            'name' => ['required' => true, 'type' => 'string'],
            'slug' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.projects.agent-exposure.update' => [
            'agent_exposure' => ['enum' => ['inherit', 'exposed', 'hidden'], 'required' => true, 'type' => 'string'],
        ],
        'api.v3.projects.ai-crawlers.update' => [
            'search' => ['enum' => ['inherit', 'allow', 'refuse'], 'type' => 'string'],
            'training' => ['enum' => ['inherit', 'allow', 'refuse'], 'type' => 'string'],
            'user' => ['enum' => ['inherit', 'allow', 'refuse'], 'type' => 'string'],
        ],
        'api.v3.projects.analytics.show' => [
            'days' => ['type' => 'integer'],
        ],
        'api.v3.projects.analytics.update' => [
            'analytics_enabled' => ['required' => true, 'type' => 'boolean'],
            'broken_link_reports_enabled' => ['required' => true, 'type' => 'boolean'],
            'days' => ['type' => 'integer'],
        ],
        'api.v3.projects.api-references.reference' => [
            'renderer' => ['enum' => ['redoc', 'swagger_ui'], 'nullable' => true, 'required' => true, 'type' => 'string'],
        ],
        'api.v3.projects.api-references.renderer' => [
            'renderer' => ['enum' => ['redoc', 'swagger_ui'], 'required' => true, 'type' => 'string'],
        ],
        'api.v3.projects.api-references.try-it-out' => [
            'origins' => [
                'required' => true,
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
        ],
        'api.v3.projects.bindings.group-mappings.store' => [
            'provider_group' => ['required' => true, 'type' => 'string'],
            'reader_group' => ['type' => 'string'],
            'role' => ['type' => 'string'],
            'scope' => ['enum' => ['installation', 'organisation', 'collection', 'project'], 'type' => 'string'],
            'scope_id' => ['format' => 'uuid', 'nullable' => true],
        ],
        'api.v3.projects.bindings.secrets' => [
            'secrets' => [
                'required' => true,
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
        ],
        'api.v3.projects.bindings.store' => [
            'config' => ['type' => 'array'],
            'name' => ['required' => true, 'type' => 'string'],
            'secrets' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'shareable' => ['type' => 'boolean'],
            'type' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.projects.bindings.test-login' => [
            'address' => ['format' => 'ip', 'nullable' => true],
            'credential' => ['nullable' => true, 'type' => 'string'],
            'host' => ['nullable' => true, 'type' => 'string'],
            'password' => ['nullable' => true, 'type' => 'string'],
        ],
        'api.v3.projects.bindings.transition' => [
            'state' => ['enum' => ['draft', 'verifying', 'active', 'degraded', 'disabled'], 'required' => true, 'type' => 'string'],
        ],
        'api.v3.projects.policy-simulations.store' => [
            'address' => ['format' => 'ip', 'nullable' => true],
            'host' => ['required' => true, 'type' => 'string'],
            'identity' => ['enum' => ['anonymous', 'reader', 'member'], 'type' => 'string'],
            'path' => ['type' => 'string'],
            'subject' => ['format' => 'uuid', 'nullable' => true, 'type' => 'string'],
            'surface' => ['enum' => ['proxy', 'download', 'search', 'addons'], 'type' => 'string'],
        ],
        'api.v3.projects.reader-policy.rules.store' => [
            'effect' => ['enum' => ['allow', 'deny'], 'required' => true, 'type' => 'string'],
            'grant_ttl_seconds' => ['type' => 'integer'],
            'label' => ['required' => true, 'type' => 'string'],
            'languages' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'listed' => ['nullable' => true, 'type' => 'boolean'],
            'paths' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'position' => ['type' => 'integer'],
            'public_cache' => ['type' => 'boolean'],
            'requirement' => ['required' => true, 'type' => 'array'],
            'shadow' => ['type' => 'boolean'],
            'versions' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
        ],
        'api.v3.projects.reader-policy.store' => [
            'allow_network_only_access' => ['type' => 'boolean'],
        ],
        'api.v3.projects.reader-sessions.revoke' => [
            'reason' => ['type' => 'string'],
        ],
        'api.v3.projects.redirects.store' => [
            'description' => ['nullable' => true, 'type' => 'string'],
            'forced' => ['type' => 'boolean'],
            'from' => ['required' => true, 'type' => 'string'],
            'kind' => ['required' => true, 'type' => 'string'],
            'position' => ['type' => 'integer'],
            'status' => ['type' => 'integer'],
            'to' => ['type' => 'string'],
        ],
        'api.v3.projects.redirects.update' => [
            'enabled' => ['required' => true, 'type' => 'boolean'],
        ],
        'api.v3.projects.share-credentials.store' => [
            'binding_id' => ['format' => 'uuid', 'required' => true],
            'expires_at' => ['format' => 'date', 'nullable' => true],
            'for_agents' => ['type' => 'boolean'],
            'kind' => ['enum' => ['shared_link', 'reader_token'], 'required' => true, 'type' => 'string'],
            'label' => ['required' => true, 'type' => 'string'],
            'max_uses' => ['nullable' => true, 'type' => 'integer'],
            'password' => ['nullable' => true, 'type' => 'string'],
            'paths' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'versions' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
        ],
        'api.v3.projects.store' => [
            'description' => ['nullable' => true, 'type' => 'string'],
            'name' => ['required' => true, 'type' => 'string'],
            'slug' => ['required' => true, 'type' => 'string'],
            'versioning_scheme' => ['enum' => ['lang_and_version', 'multi_version', 'single_version'], 'type' => 'string'],
            'visibility' => ['enum' => ['public', 'authenticated', 'members', 'restricted'], 'type' => 'string'],
        ],
        'api.v3.projects.theme-assets.store' => [
            'file' => ['required' => true, 'type' => 'file'],
            'kind' => ['enum' => ['logo', 'favicon', 'social_card', 'font'], 'required' => true, 'type' => 'string'],
            'label' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.projects.theme-revisions.preview' => [
            'version' => ['type' => 'string'],
        ],
        'api.v3.projects.theme-revisions.publish' => [
            'override_contrast' => ['type' => 'boolean'],
            'reason' => ['type' => 'string'],
        ],
        'api.v3.projects.theme-revisions.store' => [
            'chrome' => ['type' => 'array'],
            'email' => ['type' => 'array'],
            'locks' => ['type' => 'array'],
            'tokens' => ['required' => true, 'type' => 'array'],
        ],
        'api.v3.projects.update' => [
            'addons_search_selector' => ['nullable' => true, 'type' => 'string'],
            'addons_search_takeover' => ['type' => 'boolean'],
            'anonymous_build_logs' => ['type' => 'boolean'],
            'chrome_mode' => ['type' => 'string'],
            'description' => ['nullable' => true, 'type' => 'string'],
            'fork_builds_enabled' => ['type' => 'boolean'],
            'merge_policy' => ['type' => 'string'],
            'name' => ['type' => 'string'],
            'notify_development_version' => ['type' => 'boolean'],
            'notify_old_version' => ['type' => 'boolean'],
            'notify_pull_request' => ['type' => 'boolean'],
            'pin_channels_to_top' => ['type' => 'boolean'],
            'version_comparator' => ['type' => 'string'],
            'version_order' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
        ],
        'api.v3.projects.visibility' => [
            'visibility' => ['enum' => ['public', 'authenticated', 'members', 'restricted'], 'required' => true, 'type' => 'string'],
        ],
        'api.v3.reader-identities.sessions.revoke' => [
            'reason' => ['type' => 'string'],
        ],
        'api.v3.repositories.store' => [
            'credential_id' => ['nullable' => true, 'type' => 'string'],
            'provider' => ['type' => 'string'],
            'provider_repo_id' => ['nullable' => true, 'type' => 'string'],
            'submodules_enabled' => ['type' => 'boolean'],
            'url' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.repositories.webhook.store' => [
            'new_secret' => ['type' => 'boolean'],
            'signing_token' => ['type' => 'string'],
        ],
        'api.v3.repository-credentials.repositories.index' => [
            'cursor' => ['type' => 'string'],
            'owner' => [],
        ],
        'api.v3.repository-credentials.store' => [
            'host' => ['nullable' => true, 'type' => 'string'],
            'name' => ['required' => true, 'type' => 'string'],
            'provider' => ['enum' => ['github', 'gitlab', 'bitbucket_cloud', 'bitbucket_server', 'gitea', 'forgejo', 'generic'], 'required' => true, 'type' => 'string'],
            'token' => ['required' => true, 'type' => 'string'],
            'username' => ['nullable' => true, 'type' => 'string'],
        ],
        'api.v3.role-assignments.store' => [
            'project' => ['nullable' => true, 'type' => 'string'],
            'role' => ['enum' => ['org_admin', 'org_member', 'org_auditor', 'project_admin', 'project_maintainer', 'project_writer', 'project_reader'], 'required' => true, 'type' => 'string'],
            'user' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.schedules.store' => [
            'cron_expression' => ['required' => true, 'type' => 'string'],
            'enabled' => ['type' => 'boolean'],
            'timezone' => ['type' => 'string'],
            'version' => ['nullable' => true, 'type' => 'string'],
        ],
        'api.v3.schedules.update' => [
            'cron_expression' => ['type' => 'string'],
            'enabled' => ['type' => 'boolean'],
            'timezone' => ['type' => 'string'],
        ],
        'api.v3.teams.members.store' => [
            'user_id' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.teams.store' => [
            'name' => ['required' => true, 'type' => 'string'],
            'slug' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.teams.update' => [
            'name' => ['type' => 'string'],
            'slug' => ['type' => 'string'],
        ],
        'api.v3.tokens.rotate' => [
            'expires_at' => ['format' => 'date', 'nullable' => true],
            'overlap_until' => ['format' => 'date', 'nullable' => true],
        ],
        'api.v3.tokens.store' => [
            'capabilities' => [
                'required' => true,
                'type' => 'array',
                'items' => ['required' => true, 'type' => 'string'],
            ],
            'cidr_allowlist' => ['nullable' => true, 'type' => 'string'],
            'expires_at' => ['format' => 'date', 'nullable' => true],
            'name' => ['required' => true, 'type' => 'string'],
            'scope' => ['type' => 'string'],
            'scope_id' => ['nullable' => true, 'type' => 'string'],
        ],
        'api.v3.versions.destroy' => [
            'artifacts_only' => ['type' => 'boolean'],
        ],
        'api.v3.versions.held-change' => [
            'event' => ['type' => 'string'],
            'reason' => ['type' => 'string'],
        ],
        'api.v3.versions.rollback' => [
            'reason' => ['nullable' => true, 'type' => 'string'],
        ],
        'api.v3.versions.store' => [
            'active' => ['type' => 'boolean'],
            'kind' => ['enum' => ['channel', 'release'], 'type' => 'string'],
            'language' => ['type' => 'string'],
            'listed' => ['type' => 'boolean'],
            'slug' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.versions.update' => [
            'active' => ['type' => 'boolean'],
            'layout' => ['nullable' => true, 'type' => 'array'],
            'listed' => ['type' => 'boolean'],
            'slug' => ['type' => 'string'],
        ],
        'api.v3.versions.uploads.store' => [
            'archive' => ['required' => true, 'type' => 'file'],
            'publish_over_pin' => ['type' => 'boolean'],
        ],
        'api.v3.versions.visibility' => [
            'visibility' => ['enum' => ['public', 'authenticated', 'members', 'restricted'], 'required' => true, 'type' => 'string'],
        ],
        'api.v3.webhook-endpoints.deliveries.index' => [
            'state' => [],
        ],
        'api.v3.webhook-endpoints.store' => [
            'events' => [
                'required' => true,
                'type' => 'array',
                'items' => ['required' => true, 'type' => 'string'],
            ],
            'label' => ['nullable' => true, 'type' => 'string'],
            'project_id' => ['nullable' => true, 'type' => 'string'],
            'shape' => ['enum' => ['docup', 'slack', 'teams'], 'type' => 'string'],
            'url' => ['required' => true, 'type' => 'string'],
        ],
        'api.v3.webhook-endpoints.update' => [
            'events' => [
                'type' => 'array',
                'items' => ['required' => true, 'type' => 'string'],
            ],
            'label' => ['nullable' => true, 'type' => 'string'],
            'state' => ['enum' => ['active', 'disabled'], 'type' => 'string'],
            'url' => ['type' => 'string'],
        ],
    ];
}
