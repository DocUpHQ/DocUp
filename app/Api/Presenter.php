<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Api;

use App\Access\SimulationAnswer;
use App\Analytics\AnalyticsReports;
use App\Audit\AuditPayloads;
use App\Auth\MfaEnforcement;
use App\Auth\Providers\Oidc\AuthorisationRequest;
use App\Branding\BrandingToken;
use App\Branding\DeliveredTheme;
use App\Domains\DnsInstructions;
use App\Domains\HeaderPolicies;
use App\Mcp\AgentSimulationView;
use App\Models\ApiToken;
use App\Models\AutomationRule;
use App\Models\BuildRequest;
use App\Models\BuildSchedule;
use App\Models\Collection;
use App\Models\CollectionProject;
use App\Models\Component;
use App\Models\ComponentGrant;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\ComponentVariable;
use App\Models\Domain;
use App\Models\DomainClaim;
use App\Models\DomainMount;
use App\Models\HttpHeaderPolicy;
use App\Models\Invitation;
use App\Models\NotificationSubscription;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\ProjectVersionManifest;
use App\Models\RedirectRule;
use App\Models\Repository;
use App\Models\RepositoryCredential;
use App\Models\RoleAssignment;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\ThemeAsset;
use App\Models\ThemeRevision;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Source\Hosting\ListedRepository;
use App\Support\Uuid;
use App\Versions\ExplicitVersionOrder;
use App\Versions\VersionComparator;
use App\Versions\VersioningScheme;
use App\Webhooks\WebhookSetup;
use Carbon\CarbonImmutable;

/**
 * The shape of every API v3 response body, in one place.
 *
 * 🛑 In `App\Api` rather than beside the controllers, because the Pest `laravel`
 * preset holds everything under `App\Http\Controllers` to the resource verbs —
 * correctly: a class in that namespace with ten public methods reads as a
 * controller with ten routes. The response contract is not a controller, and
 * §8.19.1's OpenAPI document will want a home next to it.
 *
 * 🛑 **One home, because §8.19.1 requires the OpenAPI document to be validated
 * in CI against live responses.** A `present()` private per controller is the
 * same body written eight times, and the first one to drift from the schema
 * drifts silently — a resource whose `GET` and `POST` disagree about a field
 * name is a contract a generated client cannot satisfy. It also means an action
 * extracted to its own controller (§8.7.7's ceiling, §8.10.4's proof) keeps
 * returning the body its sibling returns, rather than a second rendering of the
 * same row.
 *
 * 🛑 **Identifiers are canonical UUID text, never raw bytes.** §9.1 makes every
 * primary key a `BINARY(16)`, which is not valid UTF-8 and would make the
 * response unserialisable — so the conversion happens here, once, rather than
 * being remembered per field.
 *
 * Static methods rather than an injected service: this has no state and no
 * dependencies, and making it injectable would invite a future author to put a
 * database read in it.
 */
final class Presenter
{
    /** @return array<string, mixed> */
    public static function organisation(Organisation $organisation): array
    {
        return [
            'id' => $organisation->uuid,
            'name' => $organisation->name,
            'slug' => $organisation->slug,
            'default_timezone' => $organisation->default_timezone,
            /*
             * Both halves of §8.13.4, because one of them alone is misleading:
             * the tenant's own switch, and whether the installation requires
             * enforcement regardless. An operator reading `false` with no
             * second field would conclude enforcement is off. Read through
             * {@see MfaEnforcement} because §8.13.4's ordering rule has one
             * home and an architecture test keeps it there.
             */
            'mfa_required' => MfaEnforcement::organisationRequires($organisation),
            'mfa_required_by_installation' => MfaEnforcement::installationRequires(),
            'created_at' => $organisation->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function project(Project $project): array
    {
        return [
            'id' => $project->uuid,
            'slug' => $project->slug,
            'name' => $project->name,
            'description' => $project->description,
            'visibility' => $project->visibility->value,
            'merge_policy' => $project->merge_policy,
            // §8.5.10's opt-in, readable because it is writable (RM-416).
            'fork_builds_enabled' => (bool) $project->fork_builds_enabled,
            // §8.5.22's opt-in, readable because it is writable (RM-845).
            'anonymous_build_logs' => (bool) $project->anonymous_build_logs,
            /*
             * §8.6.9's scheme, which decides how many segments of §7.3's
             * grammar this project's URLs carry. Readable because it is
             * settable at creation and nowhere else: a client that
             * can send a field and not read it back has no way to check it
             * landed, and for this field "did it land" is the difference
             * between `/install.html` and `/en/latest/install.html`.
             */
            'versioning_scheme' => VersioningScheme::of($project->getAttribute('versioning_scheme'))->value,
            /*
             * §8.15's reader-chrome settings and §8.6.5's ordering (RM-55 D1-03,
             * RM-111 A-12), readable for the reason the scheme
             * is: they are now writable, and a write a client cannot read back
             * is one it cannot check.
             */
            'reader_chrome' => [
                'mode' => (string) $project->getAttribute('chrome_mode'),
                'notify_old_version' => (bool) $project->notify_old_version,
                'notify_development_version' => (bool) $project->notify_development_version,
                'notify_pull_request' => (bool) $project->notify_pull_request,
                'search_takeover' => (bool) $project->addons_search_takeover,
                'search_selector' => $project->getAttribute('addons_search_selector'),
            ],
            'version_ordering' => [
                'comparator' => VersionComparator::fromStored($project->version_comparator)->value,
                'pin_channels_to_top' => (bool) $project->pin_channels_to_top,
                'order' => ExplicitVersionOrder::slugsOf($project->getAttribute('version_order')),
            ],
            'created_at' => $project->created_at?->toJSON(),
        ];
    }

    /**
     * How many reader sessions a revocation ended (§8.12.15, RM-373).
     *
     * @return array{sessions_revoked: int}
     */
    public static function readerSessionsRevoked(int $count): array
    {
        return ['sessions_revoked' => $count];
    }

    /**
     * §8.8.7's held change, decided (RM-366): what was decided, and whether
     * the version serves the change now.
     *
     * @param  string  $decision  `approved` or `rejected`
     * @return array{decision: string, published: bool}
     */
    public static function heldChangeDecision(string $decision, bool $published): array
    {
        return ['decision' => $decision, 'published' => $published];
    }

    /**
     * A build somebody asked for (RM-408): the request, before and after it
     * has a build. `build_id` is null until a worker starts one.
     *
     * @return array{id: string, project_version_id: string, trigger: string, state: string, build_id: string|null, created_at: string|null}
     */
    public static function buildRequest(BuildRequest $request): array
    {
        return [
            'id' => Uuid::toText($request->id),
            'project_version_id' => Uuid::toText($request->project_version_id),
            'trigger' => $request->trigger,
            'state' => $request->state,
            'build_id' => $request->build_id === null ? null : Uuid::toText($request->build_id),
            'created_at' => $request->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function version(ProjectVersion $version): array
    {
        return [
            'id' => $version->uuid,
            'project_id' => Uuid::toText($version->project_id),
            'slug' => $version->slug,
            'kind' => $version->kind,
            'language' => $version->language,
            'active' => $version->active,
            'listed' => $version->listed,
            'published' => $version->published,
            'visibility' => $version->visibility->value,
            'publish_mode' => $version->publish_mode,
            'pinned' => $version->pinned,
            // §8.7.6's layout tree, null for one section per component (RM-563).
            'layout' => $version->layout_json,
            'published_manifest_id' => $version->published_manifest_id === null
                ? null
                : Uuid::toText($version->published_manifest_id),
            'created_at' => $version->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function repository(Repository $repository): array
    {
        return [
            'id' => $repository->uuid,
            'provider' => $repository->provider->value,
            'provider_host' => $repository->provider_host,
            'provider_repo_id' => $repository->provider_repo_id,
            /*
             * 🛑 `clone_url` is published and the credential is not, which is
             * the §8.3.8 distinction: the normalised URL is `host[:port]/path`
             * with no userinfo, and `clone_url` is what was typed minus
             * anything the policy stripped. Neither can carry a secret —
             * `GitUrlPolicy` refuses a URL with userinfo in it (§14.2) — so
             * publishing them is safe, and saying so here is cheaper than
             * somebody checking again.
             */
            'normalised_url' => $repository->normalised_url,
            'clone_url' => $repository->clone_url,
            'submodules_enabled' => $repository->submodules_enabled,
            'state' => $repository->state,
            'webhook_state' => $repository->webhook_state,
            'credential_id' => $repository->credential_id === null ? null : Uuid::toText($repository->credential_id),
            'created_at' => $repository->created_at?->toJSON(),
        ];
    }

    /**
     * An account at a provider (§8.3.3).
     *
     * 🛑 Which server it is for, and nothing it was sealed from.
     *
     * @return array<string, mixed>
     */
    public static function repositoryCredential(RepositoryCredential $credential): array
    {
        return [
            'id' => $credential->uuid,
            'name' => $credential->display_name,
            'kind' => $credential->kind->value,
            'provider' => $credential->provider->value,
            'host' => $credential->provider_host,
            'state' => $credential->state,
            'last_used_at' => $credential->last_used_at?->toJSON(),
            'created_at' => $credential->created_at?->toJSON(),
        ];
    }

    /**
     * An organisation, workspace or project an account can reach (§8.3.7).
     *
     * @return array<string, mixed>
     */
    public static function hostedOwner(string $name): array
    {
        return ['name' => $name];
    }

    /**
     * A repository an account can reach, connected or not (§8.3.7).
     *
     * @return array<string, mixed>
     */
    public static function hostedRepository(ListedRepository $repository): array
    {
        return [
            'provider_repo_id' => $repository->id,
            'full_name' => $repository->fullName,
            'clone_url' => $repository->cloneUrl,
            'private' => $repository->private,
            'archived' => $repository->archived,
            'default_branch' => $repository->defaultBranch,
            'description' => $repository->description,
        ];
    }

    /**
     * What setting up a webhook came to, and the values to add it with by hand
     * (§8.3.6). The secret is never in here.
     *
     * @return array<string, mixed>
     */
    public static function webhookSetup(Repository $repository, WebhookSetup $setup): array
    {
        return [
            'repository_id' => $repository->uuid,
            'state' => $setup->state,
            'reason' => $setup->refusal?->value,
            'url' => $setup->address,
            'content_type' => WebhookSetup::CONTENT_TYPE,
            'events' => $setup->events,
        ];
    }

    /** @return array<string, mixed> */
    public static function component(Component $component): array
    {
        return [
            'id' => $component->uuid,
            'key' => $component->key,
            'name' => $component->name,
            'min_access' => $component->min_access->value,
            'owner_team_id' => $component->owner_team_id === null
                ? null
                : Uuid::toText($component->owner_team_id),
            'default_base_url_mode' => $component->default_base_url_mode,
            // §8.4.8's advisory path from the latest trusted build's `.docup.yaml` (RM-824); never applied.
            'suggested_mount_path' => $component->suggested_mount_path,
            'state' => $component->state,
            'created_at' => $component->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function componentSource(ComponentSource $source): array
    {
        return [
            'id' => $source->uuid,
            'component_id' => Uuid::toText($source->component_id),
            'repository_id' => Uuid::toText($source->repository_id),
            'source_path' => $source->source_path,
            'module' => $source->module,
            'priority' => $source->priority,
            'path_filters' => $source->path_filters,
            'state' => $source->state,
            'created_at' => $source->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function componentMount(ComponentMount $mount): array
    {
        return [
            'id' => $mount->uuid,
            'component_id' => Uuid::toText($mount->component_id),
            'mount_path' => $mount->mount_path,
            'is_primary' => $mount->is_primary,
            'is_required' => $mount->is_required,
            'base_url_mode' => $mount->base_url_mode,
            'selector_kind' => $mount->selector_kind,
            'selector_value' => $mount->selector_value,
            'mirror_fallback' => $mount->mirror_fallback,
            'shadowing_override' => $mount->shadowing_override,
            /*
             * §8.7.7's snapshot, not the component's current ceiling. A caller
             * comparing the two is asking the question that requirement's
             * re-validation exists to answer.
             */
            'min_access_snapshot' => $mount->min_access_snapshot->value,
        ];
    }

    /** @return array<string, mixed> */
    public static function team(Team $team): array
    {
        return [
            'id' => $team->uuid,
            'name' => $team->name,
            'slug' => $team->slug,
            'created_at' => $team->created_at?->toJSON(),
        ];
    }

    /**
     * Membership of a team (§8.2.3).
     *
     * 🛑 The user's name and email are published, and nothing else about them.
     * §8.22's classification puts `team_members.user_id` at `pseudonymous`, and
     * a membership listing that returned the whole user row would publish MFA
     * state and sign-in history to anybody holding `organisation.team.manage`
     * — a capability about naming groups of people, not about auditing them.
     *
     * @return array<string, mixed>
     */
    public static function teamMember(TeamMember $member, ?User $user = null): array
    {
        return [
            'id' => $member->uuid,
            'team_id' => Uuid::toText($member->team_id),
            'user_id' => Uuid::toText($member->user_id),
            'name' => $user?->name,
            'email' => $user?->email,
            'created_at' => $member->created_at?->toJSON(),
        ];
    }

    /**
     * A person's role in the organisation or on one of its projects (§8.2.3,
     * §12.1).
     *
     * The person's name and email are published, as {@see self::teamMember()}
     * publishes them, and for the same reason: a role list nobody can put a
     * name to cannot be reviewed.
     *
     * @return array<string, mixed>
     */
    public static function roleAssignment(RoleAssignment $assignment, ?User $user = null): array
    {
        return [
            'id' => $assignment->uuid,
            'user_id' => Uuid::toText($assignment->subject_id),
            'name' => $user?->name,
            'email' => $user?->email,
            'role' => $assignment->role->value,
            'scope_type' => $assignment->scope_type->value,
            'scope_id' => $assignment->scope_id === null ? null : Uuid::toText($assignment->scope_id),
            'source' => $assignment->source,
            'expires_at' => $assignment->expires_at?->toJSON(),
            'created_at' => $assignment->created_at?->toJSON(),
        ];
    }

    /**
     * An open invitation (§8.2.4).
     *
     * 🛑 **No code, ever.** Only its hash is stored, so it could not be
     * returned if anybody wanted it to be; the acceptance link is returned
     * once, by the call that issued it, beside this.
     *
     * @return array<string, mixed>
     */
    public static function invitation(Invitation $invitation): array
    {
        return [
            'id' => $invitation->uuid,
            'email' => $invitation->email,
            'role' => $invitation->role->value,
            'scope_type' => $invitation->scope_type->value,
            'scope_id' => $invitation->scope_id === null ? null : Uuid::toText($invitation->scope_id),
            'expires_at' => $invitation->expires_at?->toJSON(),
            'created_at' => $invitation->created_at?->toJSON(),
        ];
    }

    /**
     * §8.7.8's cross-team mounting permission.
     *
     * @return array<string, mixed>
     */
    public static function componentGrant(ComponentGrant $grant): array
    {
        return [
            'id' => $grant->uuid,
            'component_id' => Uuid::toText($grant->component_id),
            'team_id' => Uuid::toText($grant->team_id),
            'capability' => $grant->capability,
            'granted_by' => $grant->granted_by === null
                ? null
                : Uuid::toText($grant->granted_by),
            'created_at' => $grant->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function collection(Collection $collection): array
    {
        return [
            'id' => $collection->uuid,
            'slug' => $collection->slug,
            'name' => $collection->name,
            'prefix_convention' => $collection->prefix_convention,
            'parent_project_id' => $collection->parent_project_id === null
                ? null
                : Uuid::toText($collection->parent_project_id),
            'created_at' => $collection->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function collectionProject(CollectionProject $membership): array
    {
        return [
            'id' => $membership->uuid,
            'collection_id' => Uuid::toText($membership->collection_id),
            'project_id' => Uuid::toText($membership->project_id),
            'alias' => $membership->alias,
            'position' => $membership->position,
            /*
             * §8.2.5's subproject URL is served by a domain mount, and whether
             * one exists is the difference between a member of a collection and
             * a member that is reachable. Published because an operator
             * debugging a 404 under `/projects/<alias>/` needs to know which.
             */
            'domain_mount_id' => $membership->domain_mount_id === null
                ? null
                : Uuid::toText($membership->domain_mount_id),
        ];
    }

    /**
     * §8.8's composed manifest for one version.
     *
     * 🛑 `mounts_json`, `nav_json` and `xref_json` are published whole. They
     * are the composition's own record of what was assembled from where, which
     * is what makes §8.8's drift gate auditable from outside — and they contain
     * nothing a reader of the documentation could not infer by reading it. The
     * fields are deliberately not reshaped: a caller comparing two revisions
     * needs the bytes the composer wrote, not a presentation of them.
     *
     * @return array<string, mixed>
     */
    public static function versionManifest(ProjectVersionManifest $manifest): array
    {
        return [
            'id' => $manifest->uuid,
            'project_version_id' => Uuid::toText($manifest->project_version_id),
            'revision' => $manifest->revision,
            'mounts' => $manifest->mounts_json,
            'nav' => $manifest->nav_json,
            'xref' => $manifest->xref_json,
            'created_at' => $manifest->created_at?->toJSON(),
        ];
    }

    /**
     * §8.5.25's build environment variable.
     *
     * 🛑 **A secret's value is absent, and so is its length.** The requirement
     * is "never returned by any API or UI" — and a length is a fact about a
     * secret that narrows a guess, which is why `value` is simply missing for
     * a secret rather than present and redacted to a fixed-width mask that
     * leaks nothing, or a variable-width one that leaks everything.
     *
     * `has_value` is published instead, because the question a caller actually
     * has is whether the variable is set at all — a secret with no ciphertext
     * is a row the build path skips, and without this field it would look
     * identical to a configured one.
     *
     * @return array<string, mixed>
     */
    public static function componentVariable(ComponentVariable $variable): array
    {
        $body = [
            'id' => $variable->uuid,
            'component_id' => Uuid::toText($variable->component_id),
            'name' => $variable->name,
            'public' => $variable->is_public,
            'has_value' => $variable->is_public
                ? $variable->public_value !== null
                : $variable->ciphertext !== null,
            'created_at' => $variable->created_at?->toJSON(),
            'updated_at' => $variable->updated_at?->toJSON(),
        ];

        if ($variable->is_public) {
            $body['value'] = $variable->public_value;
        }

        return $body;
    }

    /**
     * §8.11.2's redirect rule.
     *
     * @return array<string, mixed>
     */
    public static function redirectRule(RedirectRule $rule): array
    {
        return [
            'id' => $rule->uuid,
            'project_id' => Uuid::toText($rule->project_id),
            'position' => $rule->position,
            'kind' => $rule->kind->value,
            'forced' => $rule->forced,
            'from_pattern' => $rule->from_pattern,
            'to_target' => $rule->to_target,
            'status' => $rule->status,
            'enabled' => $rule->enabled,
            'description' => $rule->description,
            'created_at' => $rule->created_at?->toJSON(),
            'updated_at' => $rule->updated_at?->toJSON(),
        ];
    }

    /**
     * §8.10.22's per-domain response header.
     *
     * 🛑 `emitted_at_edge` is published. It said `false` while no response
     * carried a stored header, so an operator who set one and received a
     * `200` was not misled; since RM-816 it is `true`
     * ({@see HeaderPolicies::EMITTED_AT_EDGE}). A field is how a client finds
     * out; a comment in the source is not.
     *
     * @return array<string, mixed>
     */
    public static function headerPolicy(HttpHeaderPolicy $policy): array
    {
        return [
            'id' => $policy->uuid,
            'domain_id' => Uuid::toText($policy->domain_id),
            'name' => $policy->name,
            'value' => $policy->value,
            'enabled' => $policy->enabled,
            'emitted_at_edge' => HeaderPolicies::EMITTED_AT_EDGE,
            'created_at' => $policy->created_at?->toJSON(),
            'updated_at' => $policy->updated_at?->toJSON(),
        ];
    }

    /**
     * §8.6.8's automation rule.
     *
     * @return array<string, mixed>
     */
    public static function automationRule(AutomationRule $rule): array
    {
        return [
            'id' => $rule->uuid,
            'project_id' => Uuid::toText($rule->project_id),
            'position' => $rule->position,
            'label' => $rule->label,
            'trigger' => $rule->trigger->value,
            'action' => $rule->action->value,
            'ref_kind' => $rule->ref_kind,
            'ref_pattern' => $rule->ref_pattern,
            'path_globs' => $rule->path_globs,
            'commit_message_pattern' => $rule->commit_message_pattern,
            'pr_label' => $rule->pr_label,
            'enabled' => $rule->enabled,
            'continue_matching' => $rule->continue_matching,
            'last_fired_at' => $rule->last_fired_at?->toJSON(),
        ];
    }

    /**
     * §8.5.4's build schedule.
     *
     * `next_run_at` is the field that makes this resource usable: it is the
     * only way a caller can tell a working schedule from a cron expression
     * that matches nothing, without waiting for the time it did not fire.
     *
     * @return array<string, mixed>
     */
    public static function buildSchedule(BuildSchedule $schedule): array
    {
        return [
            'id' => $schedule->uuid,
            'project_id' => Uuid::toText($schedule->project_id),
            'project_version_id' => $schedule->project_version_id === null
                ? null
                : Uuid::toText($schedule->project_version_id),
            'cron_expression' => $schedule->cron_expression,
            'timezone' => $schedule->timezone,
            'enabled' => $schedule->enabled,
            'last_run_at' => $schedule->last_run_at?->toJSON(),
            'next_run_at' => $schedule->next_run_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function domain(Domain $domain): array
    {
        return [
            'id' => $domain->uuid,
            'host' => $domain->host,
            'kind' => $domain->kind,
            'state' => $domain->state,
            'verification_method' => $domain->verification_method,
            /*
             * The challenge token is returned on purpose. §8.10.4 has the
             * operator publish it in DNS, so it is public by construction —
             * {@see \App\Domains\Challenge} is where the comment explaining
             * that it is not a secret lives.
             */
            'verification_token' => $domain->verification_token,
            'shared_origin' => $domain->shared_origin,
            'verified_at' => $domain->verified_at?->toJSON(),
            'last_checked_at' => $domain->last_checked_at?->toJSON(),
            'failing_since' => $domain->failing_since?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function domainClaim(DomainClaim $claim): array
    {
        return [
            'id' => $claim->uuid,
            'apex' => $claim->apex,
            'state' => $claim->state,
            // Published in DNS by design — see self::domain()'s note.
            'token' => $claim->token,
        ];
    }

    /** @return array<string, mixed> */
    public static function domainMount(DomainMount $mount): array
    {
        /** @var list<string>|null $scope */
        $scope = is_string($mount->version_scope)
            ? (array) json_decode($mount->version_scope, true, 512, JSON_THROW_ON_ERROR)
            : null;

        return [
            'id' => $mount->uuid,
            'domain_id' => Uuid::toText($mount->domain_id),
            'project_id' => Uuid::toText($mount->project_id),
            'path_prefix' => $mount->path_prefix,
            'mode' => $mount->mode,
            'exposure' => $mount->mount_exposure,
            'is_indexable' => $mount->is_indexable,
            'version_scope' => $scope,
            'position' => $mount->position,
        ];
    }

    /**
     * An outgoing webhook endpoint (§8.19.4, §8.19.1).
     *
     * 🛑 **No secret, ever.** The signing secret is returned exactly once, by
     * the call that minted or rotated it, and this method is the reason that
     * promise holds everywhere else: every read path in the API goes through
     * here, so there is one place to check rather than four.
     * `secret_rotated_at` and `secret_overlap_until` publish what an operator
     * needs to reason about a rotation without publishing the thing itself.
     *
     * 🛑 **The address is a secret too, for a chat hook (RM-326).** A Slack or
     * Teams incoming-hook URL is the credential that posts to the channel, and
     * the reads take `organisation.view`, which every member holds. Somebody
     * who may not manage webhooks is given the host and nothing after it. The
     * parameter has no default, so a new call site decides rather than
     * inherits.
     *
     * @param  bool  $fullAddress  whether the reader may manage webhooks here
     * @return array<string, mixed>
     */
    public static function webhookEndpoint(WebhookEndpoint $endpoint, bool $fullAddress): array
    {
        $host = parse_url((string) $endpoint->url, PHP_URL_HOST);

        return [
            'id' => $endpoint->uuid,
            'url' => $fullAddress ? $endpoint->url : (is_string($host) ? $host : ''),
            'label' => $endpoint->label,
            'events' => $endpoint->events,
            'shape' => $endpoint->shape->value,
            'project_id' => $endpoint->project_id === null ? null : Uuid::toText($endpoint->project_id),
            'state' => $endpoint->state,
            'consecutive_failures' => $endpoint->consecutive_failures,
            'secret_rotated_at' => $endpoint->rotated_at?->toJSON(),
            'secret_overlap_until' => $endpoint->hasOverlappingSecret()
                ? $endpoint->previous_expires_at?->toJSON()
                : null,
            'last_delivery_at' => $endpoint->last_delivery_at?->toJSON(),
            'last_success_at' => $endpoint->last_success_at?->toJSON(),
            'created_at' => $endpoint->created_at?->toJSON(),
        ];
    }

    /**
     * One §8.18.4 preference.
     *
     * 🛑 No address and no user identifier. §8.18.4 makes a recipient list
     * personal data with its own retention (§8.22.8), and the endpoint that
     * publishes this already answers only for the token's own holder — so
     * naming the user in the body would add nothing a client does not know
     * and would make a preference list a membership list.
     *
     * @return array<string, mixed>
     */
    public static function notificationSubscription(NotificationSubscription $subscription): array
    {
        return [
            'id' => $subscription->uuid,
            /*
             * Null is the wildcard, published as null rather than as "*" or
             * an empty string: {@see NotificationSubscription::covers()} reads
             * it that way and a client that round-trips this value must get
             * the same meaning back.
             */
            'event' => $subscription->event?->value,
            'channel' => $subscription->channel->value,
            'digest' => $subscription->digest->value,
            'project_id' => $subscription->project_id === null
                ? null
                : Uuid::toText($subscription->project_id),
            'created_at' => $subscription->created_at?->toJSON(),
            'updated_at' => $subscription->updated_at?->toJSON(),
        ];
    }

    /**
     * One row of §8.19.4's delivery log.
     *
     * 🛑 The **body is published to a manager**, and that is deliberate: an
     * operator debugging a receiver needs to see what was sent, byte for
     * byte, and §8.19.4's replay is only meaningful if they can tell what
     * they are replaying. `App\Webhooks\Outgoing\NotificationPayload` is what
     * makes it safe to publish — the body carries identifiers and never a
     * credential — and the reader it is published to holds the same
     * `organisation.webhook.manage` that could read it off the receiver.
     * The log's reads take `organisation.view`, so everybody else is given
     * null in its place (RM-326). No default, as for {@see self::webhookEndpoint()}.
     *
     * @param  bool  $withBody  whether the reader may manage webhooks here
     * @return array<string, mixed>
     */
    public static function webhookDelivery(WebhookDelivery $delivery, bool $withBody): array
    {
        return [
            'id' => $delivery->uuid,
            'endpoint_id' => Uuid::toText($delivery->endpoint_id),
            'event' => $delivery->event,
            'state' => $delivery->state,
            'attempts' => $delivery->attempts,
            'response_status' => $delivery->response_status,
            'failure' => $delivery->failure,
            'next_attempt_at' => $delivery->next_attempt_at?->toJSON(),
            'last_attempt_at' => $delivery->last_attempt_at?->toJSON(),
            'delivered_at' => $delivery->delivered_at?->toJSON(),
            'dead_lettered_at' => $delivery->dead_lettered_at?->toJSON(),
            'replay_of' => $delivery->replay_of_id === null
                ? null
                : Uuid::toText($delivery->replay_of_id),
            'body' => $withBody ? $delivery->body : null,
            'created_at' => $delivery->created_at?->toJSON(),
        ];
    }

    /**
     * §8.19.2's bearer token, as metadata (§8.19.1).
     *
     * 🛑 **Nothing here is derived from the secret, and the key set is
     * asserted whole by `TokenApiTest`.** `token_hash` is obvious; the trap is
     * `token_hash_prefix`, which looks like a harmless display aid and is a
     * published fragment of the hash — it would let somebody holding a stolen
     * listing test guesses offline without ever presenting one to this
     * installation. A positive list is used rather than a `$hidden` array for
     * exactly that reason: a column added to this table in a later phase is
     * absent from the response until somebody names it here, instead of
     * present until somebody remembers to hide it.
     *
     * 🛑 The **plaintext is never here**, in any branch. It is returned once,
     * by the mint and rotate endpoints, from the value the service hands back —
     * which is the only moment it exists in this process.
     *
     * `usable` is published because the three columns it is computed from do
     * not add up to it in an obvious way (§8.13.6: a token with no expiry is
     * not usable, which reads backwards), and a client that computed it itself
     * would get a different answer than the authenticator does.
     *
     * @return array<string, mixed>
     */
    public static function apiToken(ApiToken $token): array
    {
        return [
            'id' => $token->uuid,
            'name' => $token->name,
            'scope' => $token->scope_type->value,
            'scope_id' => $token->scope_id === null ? null : Uuid::toText($token->scope_id),
            'capabilities' => $token->capabilities,
            /*
             * §8.13.6's binding, in the canonical form it is compared in — so
             * what a client reads back is the binding in force rather than the
             * spelling somebody typed. See `ApiTokens::binding()`.
             */
            'cidr_allowlist' => $token->cidrRanges(),
            'usable' => $token->isUsable(),
            'expires_at' => $token->expires_at->toJSON(),
            'last_used_at' => $token->last_used_at?->toJSON(),
            'revoked_at' => $token->revoked_at?->toJSON(),
            'rotated_from' => $token->rotated_from_id === null
                ? null
                : Uuid::toText($token->rotated_from_id),
            'created_at' => $token->created_at?->toJSON(),
        ];
    }

    /**
     * §8.10.8's per-case DNS instructions for a hostname.
     *
     * The apex and the advertised ingress addresses come from configuration,
     * never from the request: they describe *this installation*, and a caller
     * who could name them would be told where to point their CNAME by their own
     * input.
     *
     * @return array<string, mixed>
     */
    public static function dns(Domain $domain): array
    {
        $apex = config('docup.origins.docs');

        // Read as a typed array, not cast. Psalm's Laravel plugin types a
        // config() value from the analysing machine's own environment, so
        // with DOCUP_INGRESS_ADDRESSES empty, as in CI, the cast read as an
        // empty array and failed the taint run (CI-05).
        /** @var list<string> $addresses */
        $addresses = array_values(array_map('strval', config()->array('domains.ingress_addresses', [])));

        $instructions = DnsInstructions::for(
            $domain,
            is_string($apex) && $apex !== '' ? $apex : 'localhost',
            $addresses,
        );

        return [
            'host' => $instructions->host,
            'is_apex' => $instructions->isApex,
            'records' => $instructions->records,
            'alternatives' => $instructions->alternatives,
        ];
    }

    /**
     * §8.12.25's sentence, for the page and for the API alike.
     *
     * 🛑 One shape, because §8.19.1's parity clause made the dashboard's
     * simulator and the API's the same question asked by two credentials.
     * It lived in `PolicySimulatorController` as a private method until the
     * API equivalent existed, and copying it would have been the second
     * presenter `ArchitectureTest` now refuses.
     *
     * 🛑 `rule` carries the **position**, which is what §8.12.25 asks for
     * ("by rule 7") and what §8.12.6's first-match-wins makes meaningful. The
     * label comes with it because a position alone is a number an operator has
     * to go and look up.
     *
     * @return array<string, mixed>
     */
    public static function policySimulation(SimulationAnswer $answer, ?AgentSimulationView $agent = null): array
    {
        $decision = $answer->decision;

        return [
            /*
             * §8.24.7: exposure first, then the decision, for an agent acting
             * as this identity. Null when the URL reached no version.
             */
            'agent' => $agent === null ? null : [
                'state' => $agent->state,
                'organisation_access' => $agent->organisationAccess,
                'project_exposure' => $agent->projectExposure,
                'exposed' => $agent->exposed,
                'allowed' => $agent->allowed,
            ],
            'summary' => $answer->summary(),
            'resolved' => $answer->reachedAVersion(),
            'route_rule' => $answer->routeRule,
            'rejection' => $answer->rejection,
            'redirect_to' => $answer->redirectTo,
            'project_slug' => $answer->projectSlug,
            'version_slug' => $answer->versionSlug,
            'language' => $answer->language,
            'mount_relative_path' => $answer->mountRelativePath,
            'identity_label' => $answer->identityLabel,
            'identity_groups' => $answer->identityGroups,
            'identity_groups_lapsed' => $answer->identityGroupsLapsed,
            // §8.12.19 (RM-483): the sign-in method whose outage decided this, by name.
            'degraded_binding' => $answer->degradedBinding,
            'unsimulatable' => array_map(
                static fn ($leaf): string => $leaf->value,
                $answer->unsimulatable,
            ),
            'decision' => $decision === null ? null : [
                'allowed' => $decision->allowed,
                'status' => $decision->status,
                'reason' => $decision->reason->value,
                'required' => $decision->required->value,
                'established' => $decision->established->value,
                'challenge' => $decision->mayChallenge(),
                'publicly_cacheable' => $decision->rulePubliclyCacheable,
                'satisfied_by' => $decision->satisfiedBy?->value,
                'satisfied_by_binding' => $answer->satisfiedByBinding,
                'rule' => $decision->rule === null ? null : [
                    'position' => $decision->rule->position,
                    'label' => $decision->rule->label,
                    'allow' => $decision->rule->allow,
                ],
                /*
                 * 🛑 The shadow rule is shown because §8.12.22's linter is
                 * about reachability changes and this is the one place an
                 * operator can see one coming: a shadow rule that would have
                 * matched is the next edit's behaviour, visible before the
                 * edit.
                 */
                'shadow_rule' => $decision->shadowRule === null ? null : [
                    'position' => $decision->shadowRule->position,
                    'label' => $decision->shadowRule->label,
                    'allow' => $decision->shadowRule->allow,
                ],
            ],
        ];
    }

    /**
     * §8.12.2's authentication binding.
     *
     * 🛑 No secret, sealed or otherwise: `has_secrets` says only that some are
     * set. `verified_at` is §8.12.19's human test login, the half of
     * `verifying → active` no token can supply.
     *
     * @return array<string, mixed>
     */
    public static function binding(\stdClass $row): array
    {
        $probe = is_string($row->probe ?? null) ? json_decode($row->probe, true) : null;
        $config = is_string($row->config ?? null) ? json_decode($row->config, true) : null;

        return [
            'id' => Uuid::toText((string) $row->id),
            'project_id' => is_string($row->scope_id ?? null) ? Uuid::toText($row->scope_id) : null,
            'type' => (string) $row->type,
            'name' => (string) $row->name,
            'state' => (string) $row->state,
            'shareable' => (bool) $row->shareable,
            'config' => is_array($config) ? (object) $config : new \stdClass,
            'has_secrets' => ($row->ciphertext ?? null) !== null,
            // What to register at an OpenID provider (§8.12.18, RM-439).
            'callback_url' => $row->type === 'oidc' ? AuthorisationRequest::ownCallback((string) $row->id) : null,
            'probe' => is_array($probe) ? (object) $probe : null,
            'probe_failures' => (int) ($row->probe_failures ?? 0),
            'verified_at' => self::stamp($row->verified_at ?? null),
            'created_at' => self::stamp($row->created_at ?? null),
            'updated_at' => self::stamp($row->updated_at ?? null),
        ];
    }

    /**
     * One of a sign-in method's group mappings (§8.13.7, RM-817).
     *
     * @param  string  $bindingId  raw 16 bytes
     * @param  array{id: string, provider_group: string, target: string, target_value: string, scope_type: ?string, organisation_id: ?string}  $row
     * @return array<string, mixed>
     */
    public static function groupMapping(string $bindingId, array $row): array
    {
        return [
            'id' => Uuid::toText($row['id']),
            'binding_id' => Uuid::toText($bindingId),
            'provider_group' => $row['provider_group'],
            'reader_group' => $row['target'] === 'group' ? $row['target_value'] : null,
            'role' => $row['target'] === 'role' ? $row['target_value'] : null,
            'scope' => $row['scope_type'],
            'organisation_id' => $row['organisation_id'] === null ? null : Uuid::toText($row['organisation_id']),
        ];
    }

    /**
     * §8.12.9's reader policy: fail closed, default deny, by construction.
     *
     * `policy_generation` is the project's (§10.8), which every rule write
     * moves, so a client can tell that the policy it read is still current.
     * Not the policy row's own `epoch` column, which no write moves.
     *
     * @return array<string, mixed>
     */
    public static function readerPolicy(\stdClass $row, int $policyGeneration): array
    {
        return [
            'id' => Uuid::toText((string) $row->id),
            'project_id' => Uuid::toText((string) $row->project_id),
            'fail_mode' => (string) $row->fail_mode,
            'default_effect' => (string) $row->default_effect,
            'allow_network_only_access' => (bool) $row->allow_network_only_access,
            'policy_generation' => $policyGeneration,
            'created_at' => self::stamp($row->created_at ?? null),
            'updated_at' => self::stamp($row->updated_at ?? null),
        ];
    }

    /**
     * One first-match rule of a reader policy (§8.12.9).
     *
     * @return array<string, mixed>
     */
    public static function readerPolicyRule(\stdClass $row): array
    {
        $selector = is_string($row->version_selector ?? null) ? json_decode($row->version_selector, true) : null;
        $paths = is_string($row->path_patterns ?? null) ? json_decode($row->path_patterns, true) : null;
        $requirement = is_string($row->requirement ?? null) ? json_decode($row->requirement, true) : null;

        return [
            'id' => Uuid::toText((string) $row->id),
            'position' => (int) $row->position,
            'label' => (string) $row->label,
            'effect' => (string) $row->effect,
            'requirement' => is_array($requirement) ? (object) $requirement : new \stdClass,
            'versions' => is_array($selector) && is_array($selector['slugs'] ?? null) ? array_values($selector['slugs']) : [],
            'languages' => is_array($selector) && is_array($selector['languages'] ?? null) ? array_values($selector['languages']) : [],
            'paths' => is_array($paths) ? array_values($paths) : [],
            'cache_mode' => (string) $row->cache_mode,
            'listed' => $row->listed_override === null ? null : (bool) $row->listed_override,
            'shadow' => (bool) $row->shadow,
            'grant_ttl_seconds' => $row->grant_ttl_seconds === null ? null : (int) $row->grant_ttl_seconds,
            'created_at' => self::stamp($row->created_at ?? null),
        ];
    }

    /**
     * §8.12.14's share link or §8.12.15's reader token.
     *
     * 🛑 Neither the secret nor its hash, nor the password's: the 201 that
     * issues a credential carries the secret beside `data`, once.
     *
     * @return array<string, mixed>
     */
    public static function shareCredential(\stdClass $row): array
    {
        $versions = is_string($row->version_selector ?? null) ? json_decode($row->version_selector, true) : null;
        $paths = is_string($row->path_patterns ?? null) ? json_decode($row->path_patterns, true) : null;

        return [
            'id' => Uuid::toText((string) $row->id),
            'project_id' => Uuid::toText((string) $row->project_id),
            'binding_id' => Uuid::toText((string) $row->binding_id),
            'kind' => (string) $row->kind,
            'label' => (string) $row->label,
            'versions' => is_array($versions) ? array_values($versions) : [],
            'paths' => is_array($paths) ? array_values($paths) : [],
            'has_password' => ($row->password_hash ?? null) !== null,
            // §8.24.8: whether AI agents may present it at the MCP endpoint.
            'for_agents' => str_contains((string) ($row->audiences ?? ''), 'mcp'),
            'expires_at' => self::stamp($row->expires_at ?? null),
            'max_uses' => $row->max_uses === null ? null : (int) $row->max_uses,
            'uses' => (int) $row->uses,
            'last_used_at' => self::stamp($row->last_used_at ?? null),
            'revoked_at' => self::stamp($row->revoked_at ?? null),
            'created_at' => self::stamp($row->created_at ?? null),
        ];
    }

    /**
     * §8.24.1's organisation level, as both of its endpoints answer it.
     *
     * @param  array{agent_access: string, installation: array{enabled: bool, anonymous: bool}, endpoint: string}  $access
     * @return array{agent_access: string, installation: array{enabled: bool, anonymous: bool}, endpoint: string}
     */
    public static function agentAccess(array $access): array
    {
        return [
            'agent_access' => $access['agent_access'],
            'installation' => $access['installation'],
            'endpoint' => $access['endpoint'],
        ];
    }

    /**
     * §8.24.13: which clients readers may connect, and for how long.
     *
     * @param  array{client_policy: string, grant_days: int}  $row
     * @return array{client_policy: string, grant_days: int}
     */
    public static function agentClientPolicy(array $row): array
    {
        return [
            'client_policy' => $row['client_policy'],
            'grant_days' => $row['grant_days'],
        ];
    }

    /**
     * §8.24.12: the identity provider that may connect applications, and those that could be chosen.
     *
     * @param  array{binding_id: string|null, active: bool, choices: list<array{id: string, name: string, issuer: string|null}>}  $row
     * @return array{binding_id: string|null, active: bool, choices: list<array{id: string, name: string, issuer: string|null}>}
     */
    public static function agentIdentityProvider(array $row): array
    {
        return [
            'binding_id' => $row['binding_id'],
            'active' => $row['active'],
            'choices' => $row['choices'],
        ];
    }

    /**
     * §8.24.13: a pre-registered client; its secret is in the creating response alone.
     *
     * @param  array{id: string, client_id: string, name: string, redirect_uris: list<string>, confidential: bool, created_at: string|null}  $row
     * @return array{id: string, client_id: string, name: string, redirect_uris: list<string>, confidential: bool, created_at: string|null}
     */
    public static function agentClient(array $row): array
    {
        return [
            'id' => $row['id'],
            'client_id' => $row['client_id'],
            'name' => $row['name'],
            'redirect_uris' => $row['redirect_uris'],
            'confidential' => $row['confidential'],
            'created_at' => $row['created_at'],
        ];
    }

    /**
     * §8.24.13: a client a reader tried, and the administrators' decision.
     *
     * @param  array{id: string, client_id: string, host: string|null, name: string, state: string, requested_at: string, decided_at: string|null}  $row
     * @return array{id: string, client_id: string, host: string|null, name: string, state: string, requested_at: string, decided_at: string|null}
     */
    public static function agentClientApproval(array $row): array
    {
        return [
            'id' => $row['id'],
            'client_id' => $row['client_id'],
            'host' => $row['host'],
            'name' => $row['name'],
            'state' => $row['state'],
            'requested_at' => $row['requested_at'],
            'decided_at' => $row['decided_at'],
        ];
    }

    /**
     * §8.24.14: how much agents read, through what and for whom.
     *
     * @param  array{window: array<string, mixed>, totals: array<string, int>, days: list<array<string, mixed>>, clients: list<array<string, mixed>>, readers: list<array<string, mixed>>, projects: list<array<string, mixed>>, tools: list<array<string, mixed>>, limits: array<string, int>}  $report
     * @return array{window: array<string, mixed>, totals: array<string, int>, days: list<array<string, mixed>>, clients: list<array<string, mixed>>, readers: list<array<string, mixed>>, projects: list<array<string, mixed>>, tools: list<array<string, mixed>>, limits: array<string, int>}
     */
    public static function agentUsage(array $report): array
    {
        return [
            'window' => $report['window'],
            'totals' => $report['totals'],
            'days' => $report['days'],
            'clients' => $report['clients'],
            'readers' => $report['readers'],
            'projects' => $report['projects'],
            'tools' => $report['tools'],
            'limits' => $report['limits'],
        ];
    }

    /**
     * §8.24.13: an agent that can read the organisation now, and for whom.
     *
     * @param  array{id: string, client: string, host: string|null, reader: string, binding: string|null, agreed_by: string, granted_at: string, last_used_at: string|null, expires_at: string}  $row
     * @return array{id: string, client: string, host: string|null, reader: string, binding: string|null, agreed_by: string, granted_at: string, last_used_at: string|null, expires_at: string}
     */
    public static function agentConnection(array $row): array
    {
        return [
            'id' => $row['id'],
            'client' => $row['client'],
            'host' => $row['host'],
            'reader' => $row['reader'],
            'binding' => $row['binding'],
            'agreed_by' => $row['agreed_by'],
            'granted_at' => $row['granted_at'],
            'last_used_at' => $row['last_used_at'],
            'expires_at' => $row['expires_at'],
        ];
    }

    /**
     * §8.24.1's project level, as both of its endpoints answer it.
     *
     * @param  array{agent_exposure: string, organisation_access: string, exposed: bool}  $exposure
     * @return array{agent_exposure: string, organisation_access: string, exposed: bool}
     */
    public static function agentExposure(array $exposure): array
    {
        return [
            'agent_exposure' => $exposure['agent_exposure'],
            'organisation_access' => $exposure['organisation_access'],
            'exposed' => $exposure['exposed'],
        ];
    }

    /**
     * §8.24.17's AI crawler policy, as both of its endpoints answer it.
     *
     * @param  array{kinds: list<array{kind: string, choice: string, effective: string, installation: string, agents: list<string>}>, reviewed: string}  $policy
     * @return array{kinds: list<array{kind: string, choice: string, effective: string, installation: string, agents: list<string>}>, reviewed: string}
     */
    public static function aiCrawlerPolicy(array $policy): array
    {
        return [
            'kinds' => $policy['kinds'],
            'reviewed' => $policy['reviewed'],
        ];
    }

    /**
     * §8.23.4's renderer setting, as both of its endpoints answer it.
     *
     * @param  array{default_renderer: string, renderers: list<string>, references: list<array<string, mixed>>}  $settings
     * @return array{default_renderer: string, renderers: list<string>, references: list<array<string, mixed>>}
     */
    public static function apiReferenceSettings(array $settings): array
    {
        return [
            'default_renderer' => $settings['default_renderer'],
            'renderers' => $settings['renderers'],
            'references' => $settings['references'],
        ];
    }

    /**
     * §8.17's reports for one project and window, assembled by the
     * controller from {@see AnalyticsReports}. The report's
     * own arrays pass through: their shapes are that class's documented
     * return types, and the k-anonymity threshold has already been applied.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public static function analyticsReport(array $report): array
    {
        return [
            'project_id' => $report['project_id'],
            'from' => $report['from'],
            'to' => $report['to'],
            'days' => $report['days'],
            'analytics_enabled' => $report['analytics_enabled'],
            'broken_link_reports_enabled' => $report['broken_link_reports_enabled'],
            'installation_enabled' => $report['installation_enabled'],
            'k_anonymity' => $report['k_anonymity'],
            'suppressed_queries' => $report['suppressed_queries'],
            'traffic' => $report['traffic'],
            'pages' => $report['pages'],
            'domains' => $report['domains'],
            'queries' => $report['queries'],
            'agent_queries' => $report['agent_queries'],
            'suppressed_agent_queries' => $report['suppressed_agent_queries'],
            'feedback' => $report['feedback'],
            'broken_links' => $report['broken_links'],
        ];
    }

    /**
     * One record of an organisation's audit chain (§8.22.1), in the
     * representation `docup:audit:export` writes: binary identifiers and
     * hashes as lower-case hex, the event id as a UUID, the payload decoded.
     *
     * @return array<string, mixed>
     */
    public static function auditEvent(\stdClass $row): array
    {
        $hex = static fn (mixed $value): ?string => is_string($value) ? bin2hex($value) : null;
        $payload = is_string($row->payload ?? null) ? json_decode($row->payload, true) : null;
        // RM-515: an old row's chat-hook address is reduced to its host.
        $payload = is_array($payload) ? AuditPayloads::forReader((string) $row->action, $payload) : null;

        return [
            'id' => Uuid::toText((string) $row->id),
            'occurred_at' => (string) $row->occurred_at,
            'sequence' => (int) $row->sequence,
            'chain_key' => (string) $hex($row->chain_key),
            'actor_type' => (string) $row->actor_type,
            'actor_id' => $hex($row->actor_id),
            'action' => (string) $row->action,
            'subject_type' => $row->subject_type === null ? null : (string) $row->subject_type,
            'subject_id' => $hex($row->subject_id),
            'reason_code' => $row->reason_code === null ? null : (string) $row->reason_code,
            'rule_id' => $hex($row->rule_id),
            'payload' => is_array($payload) ? (object) $payload : new \stdClass,
            'prev_hash' => $hex($row->prev_hash),
            'hash' => (string) $hex($row->hash),
        ];
    }

    /**
     * One entry of §8.15.3's token catalogue.
     *
     * @return array<string, mixed>
     */
    public static function brandingToken(BrandingToken $token): array
    {
        return [
            'name' => $token->name,
            'type' => $token->type->value,
            'group' => $token->group,
            'default' => $token->default,
            'dark' => $token->dark,
            'deepest' => $token->deepest->value,
            'purpose' => $token->purpose,
            'options' => $token->options,
            'minimum' => $token->minimum,
            'maximum' => $token->maximum,
            'max_length' => $token->maxLength,
            'asset_kind' => $token->assetKind,
        ];
    }

    /**
     * §8.14.6's theme revision. The contrast report is summarised
     * by its verdict; the full report is the dashboard's to draw.
     *
     * @return array<string, mixed>
     */
    public static function themeRevision(ThemeRevision $revision): array
    {
        return [
            'id' => Uuid::toText($revision->id),
            'project_id' => $revision->scope_id === null ? null : Uuid::toText($revision->scope_id),
            'revision_number' => $revision->revision_number,
            'state' => $revision->state,
            'tokens' => (object) $revision->tokens,
            'locks' => (object) $revision->locks,
            'chrome' => (object) $revision->chrome,
            'email' => (object) $revision->email,
            'content_hash' => $revision->content_hash,
            'contrast_verdict' => $revision->contrast_verdict,
            'contrast_override' => $revision->contrast_override,
            'published_at' => $revision->published_at?->toJSON(),
            'created_at' => $revision->created_at?->toJSON(),
        ];
    }

    /**
     * §8.14.11's asset (RM-19 D1-01). `$removed` and `$deduplicated`
     * are the upload's own answer and are omitted from a listing.
     *
     * @param  list<string>|null  $removed
     * @return array<string, mixed>
     */
    public static function themeAsset(ThemeAsset $asset, ?array $removed = null, ?bool $deduplicated = null): array
    {
        $presented = [
            'id' => Uuid::toText($asset->id),
            'kind' => $asset->kind,
            'label' => $asset->label,
            'content_hash' => $asset->content_hash,
            'media_type' => $asset->media_type,
            'byte_size' => $asset->byte_size,
            'width' => $asset->width,
            'height' => $asset->height,
            'created_at' => $asset->created_at?->toJSON(),
        ];

        if ($removed !== null) {
            $presented['removed'] = $removed;
        }

        if ($deduplicated !== null) {
            $presented['deduplicated'] = $deduplicated;
        }

        return $presented;
    }

    /**
     * §8.14.6's preview of a revision on one version (RM-19 D1-01).
     *
     * @return array<string, mixed>
     */
    public static function themePreview(ThemeRevision $revision, ?ProjectVersion $version, DeliveredTheme $delivered): array
    {
        return [
            'revision' => Uuid::toText($revision->id),
            'state' => $revision->state,
            'version' => $version?->slug,
            'branding' => $delivered->toPayload(),
        ];
    }

    /** A `DATETIME(3)` read through the query builder, as the models' `toJSON()` spells it. */
    private static function stamp(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value, 'UTC')->toJSON() : null;
    }
}
