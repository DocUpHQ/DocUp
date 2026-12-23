<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Credentials\CredentialVault;
use App\Credentials\SecretString;
use App\Egress\EgressResponse;
use App\Egress\HardenedEgressClient;
use App\Models\ComponentMount;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\RepositoryCredential;
use App\Models\VersionPreview;
use App\Previews\Announce\AnnouncementCall;
use App\Previews\Announce\AnnouncementOutcome;
use App\Previews\Announce\AnnouncementState;
use App\Previews\Announce\Dialect;
use App\Previews\Announce\Dialects\BitbucketCloudDialect;
use App\Previews\Announce\Dialects\BitbucketServerDialect;
use App\Previews\Announce\Dialects\GitHubDialect;
use App\Previews\Announce\Dialects\GitLabDialect;
use App\Previews\Announce\PreviewAnnouncement;
use App\Previews\Announce\RateLimit;
use App\Source\Provider;

/**
 * §8.20.5: the status check and the comment, and the promise never to fail a
 * build.
 *
 * > "The system MUST post pull-request status checks and a build comment
 * > with preview links and changed files, degrading gracefully — never
 * > failing a build — when a provider's API rate limit is hit."
 *
 * 🛑 **`announce()` does not throw. Ever.** That is not a style choice, it
 * is the requirement, and it is the single thing most likely to be got
 * wrong by writing the happy path and letting a 429 propagate. So:
 *
 * - every provider interaction is inside one `try`, catching `\Throwable`;
 * - the return value is an {@see AnnouncementOutcome} with no error case a
 *   caller could reasonably turn into a failure;
 * - nothing reads that return value as a gate — {@see PreviewFanout} calls
 *   this for its effect, and the outcome exists for the audit trail and the
 *   tests.
 *
 * 🛑 This is DocUp's **first outbound provider API client**. Every provider
 * interaction before it was inbound (webhooks) or git over the §8.5.7
 * credential helper. It therefore goes through
 * {@see HardenedEgressClient} like everything else that leaves the
 * process — §4.3/7's sole call site — so `provider_host` is subject to
 * §8.3's address policy and a self-hosted "GitLab" at 169.254.169.254 is
 * refused before a credential is attached, not after.
 */
final readonly class PreviewAnnouncer
{
    /**
     * @param  HardenedEgressClient  $egress  the only way out (§4.3/7)
     * @param  CredentialVault  $vault  opens a provider credential (§8.3.3)
     */
    public function __construct(
        private HardenedEgressClient $egress,
        private CredentialVault $vault,
    ) {}

    /**
     * Tell a pull request about its preview.
     *
     * @param  Repository  $repository  the one the pull request is against
     */
    public function announce(
        VersionPreview $preview,
        Repository $repository,
        AnnouncementState $state,
    ): AnnouncementOutcome {
        try {
            return $this->post($preview, $repository, $state);
        } catch (\Throwable $failure) {
            /*
             * 🛑 `\Throwable`, not `EgressRefused`. The named refusals are
             * the expected failures; the ones that matter here are the
             * unexpected ones — a malformed provider body, a JSON encode
             * error on a comment carrying some unusual byte, a container
             * with no DNS. §8.20.5 does not distinguish, and a build that
             * failed because a comment could not be posted is the exact
             * outcome it forbids.
             */
            $this->record($preview, $state, AnnouncementOutcome::Refused, [
                'error' => $failure::class,
            ]);

            return AnnouncementOutcome::Refused;
        }
    }

    /**
     * The state a preview is in right now, read from its version.
     *
     * 🛑 Derived rather than passed in by the caller, so the announcement
     * cannot disagree with what the host actually serves. `published` is
     * §8.8.4's pointer: false means the manifest has never been flipped and
     * the URL 404s, whatever the build's own record says.
     */
    public function stateOf(VersionPreview $preview, ?ProjectVersion $version = null): AnnouncementState
    {
        if ($preview->state === 'closed') {
            return AnnouncementState::Removed;
        }

        $version ??= $preview->version instanceof ProjectVersion ? $preview->version : null;

        if (! $version instanceof ProjectVersion) {
            return AnnouncementState::Failed;
        }

        return $version->published === true ? AnnouncementState::Ready : AnnouncementState::Pending;
    }

    private function post(
        VersionPreview $preview,
        Repository $repository,
        AnnouncementState $state,
    ): AnnouncementOutcome {
        $dialect = self::dialectFor($repository->provider);
        $apiBase = $repository->provider->apiBase($repository->provider_host);

        if (! $dialect instanceof Dialect || $apiBase === null) {
            $this->record($preview, $state, AnnouncementOutcome::Unsupported, [
                'provider' => $repository->provider->value,
            ]);

            return AnnouncementOutcome::Unsupported;
        }

        $token = $this->tokenFor($repository);

        if (! $token instanceof SecretString) {
            // The kind says why: a deploy key or an app credential cannot call a provider's API.
            $this->record($preview, $state, AnnouncementOutcome::NoCredential, array_filter([
                'provider' => $repository->provider->value,
                'credential_kind' => $repository->credential instanceof RepositoryCredential ? $repository->credential->kind->value : null,
            ], static fn (mixed $value): bool => $value !== null));

            return AnnouncementOutcome::NoCredential;
        }

        $announcement = new PreviewAnnouncement(
            state: $state,
            apiBase: $apiBase,
            repositoryFullName: $preview->repository_full_name,
            number: $preview->number,
            headSha: $preview->head_sha,
            token: $token,
            url: $this->urlFor($preview),
            mountPaths: $this->mountPathsOf($preview),
            commentRef: $preview->comment_external_ref,
            projectSlug: VersionPreview::ofPullRequest($repository->id, $repository->provider->value, $preview->repository_full_name, $preview->number)->count() > 1
                ? $preview->project?->slug
                : null,
        );

        $authorisation = $dialect->authorise($token->reveal());

        /*
         * 🛑 The status check first, and this ordering is deliberate. It is
         * the cheaper call, the one a reviewer's merge button reads, and the
         * one that must move on every push. If a rate limit stops the pair
         * after one of them, the status check is the half worth having.
         */
        $status = $dialect->status($announcement);

        // 🛑 A refused status check is said, even when the comment is posted
        // (RM-792, B18-18). A token that may comment but not set statuses
        // left no check, and the audit said `preview.announced`.
        $statusRefused = [];

        if ($status instanceof AnnouncementCall) {
            $response = $this->send($status, $authorisation);

            if (RateLimit::describes($response)) {
                return $this->degrade($preview, $state, $response);
            }

            if (! $response->successful()) {
                $statusRefused = ['status_check_refused' => $response->status];
            }
        }

        return $this->comment($preview, $dialect, $announcement, $authorisation, $statusRefused);
    }

    /**
     * @param  array<string, string>  $authorisation
     * @param  array{status_check_refused?: int}  $statusRefused  the status check's refusal, carried into the record
     */
    private function comment(
        VersionPreview $preview,
        Dialect $dialect,
        PreviewAnnouncement $announcement,
        array $authorisation,
        array $statusRefused = [],
    ): AnnouncementOutcome {
        $existing = $announcement->commentRef;

        $call = $existing === null
            ? $dialect->createComment($announcement)
            : $dialect->updateComment($announcement, $existing);

        if (! $call instanceof AnnouncementCall) {
            /*
             * The provider cannot edit from what we store — Bitbucket Data
             * Center, which needs the comment's version. Nothing is posted
             * rather than a second comment; the status check already moved.
             */
            $this->record($preview, $announcement->state, AnnouncementOutcome::Updated, [
                'comment' => 'not_editable',
            ] + $statusRefused);

            return AnnouncementOutcome::Updated;
        }

        $response = $this->send($call, $authorisation);

        /*
         * 🛑 The comment was deleted, by somebody tidying the pull request.
         * Every later push edited a comment that was gone and recorded a
         * refusal, and the preview link never came back (RM-792, B18-19).
         * The stored id is let go and one new comment posted.
         */
        $create = $existing !== null && in_array($response->status, [404, 410], true) ? $dialect->createComment($announcement) : null;

        if ($create instanceof AnnouncementCall) {
            $preview->forceFill(['comment_external_ref' => null])->saveQuietly();
            $existing = null;
            $call = $create;
            $response = $this->send($call, $authorisation);
        }

        if (RateLimit::describes($response)) {
            return $this->degrade($preview, $announcement->state, $response);
        }

        if (! $response->successful()) {
            $this->record($preview, $announcement->state, AnnouncementOutcome::Refused, [
                'status' => $response->status,
            ] + $statusRefused);

            return AnnouncementOutcome::Refused;
        }

        if ($call->yieldsCommentRef) {
            $ref = $dialect->commentRef($response);

            if ($ref !== null) {
                /*
                 * 🛑 Stored, or every push adds a comment. It is the only way
                 * the comment is found again: nothing searches for the marker
                 * line in {@see PreviewAnnouncement::body()}.
                 */
                $preview->forceFill(['comment_external_ref' => $ref])->saveQuietly();
            }
        }

        $outcome = $existing === null ? AnnouncementOutcome::Posted : AnnouncementOutcome::Updated;

        $this->record($preview, $announcement->state, $outcome, $statusRefused);

        return $outcome;
    }

    /** @param  array<string, string>  $authorisation */
    private function send(AnnouncementCall $call, array $authorisation): EgressResponse
    {
        return $this->egress->request(
            method: $call->method,
            url: $call->url,
            headers: $call->headers + $authorisation,
            body: $call->body,
        );
    }

    /** §8.20.5's named degradation, recorded and returned. */
    private function degrade(
        VersionPreview $preview,
        AnnouncementState $state,
        EgressResponse $response,
    ): AnnouncementOutcome {
        $this->record($preview, $state, AnnouncementOutcome::RateLimited, array_filter([
            'status' => $response->status,
            'retry_after' => RateLimit::retryAfter($response),
        ], static fn (mixed $value): bool => $value !== null));

        return AnnouncementOutcome::RateLimited;
    }

    /**
     * The usable credential's token, or null.
     *
     * 🛑 `pat` and `oauth` only. A `deploy_key` is an SSH key and no
     * provider API accepts one; a `github_app` credential needs a signed-JWT
     * exchange for an installation token, which is a flow of its own and not
     * one to half-build here. Both report `no_credential` with the kind in
     * the audit payload, so an operator sees *why* nothing was posted rather
     * than finding a silent absence.
     */
    private function tokenFor(Repository $repository): ?SecretString
    {
        $credential = $repository->credential;

        if (! $credential instanceof RepositoryCredential) {
            return null;
        }

        return $this->vault->apiToken($credential);
    }

    /** The preview's URL, through §8.20.1's one derivation. */
    private function urlFor(VersionPreview $preview): ?string
    {
        $version = $preview->version;
        $project = $preview->project;

        if (! $version instanceof ProjectVersion || ! $project instanceof Project) {
            return null;
        }

        return PreviewHosts::urlFor($project, $version);
    }

    /**
     * §8.20.5's "changed files", as the mounts the pull request affects.
     *
     * See {@see PreviewAnnouncement::body()} for why mounts rather than
     * files. Read from the preview's own version, so the list is what the
     * preview actually composes rather than what the payload claimed.
     *
     * @return list<string>
     */
    private function mountPathsOf(VersionPreview $preview): array
    {
        $mountId = $preview->component_mount_id;

        if ($mountId === null) {
            return [];
        }

        $path = ComponentMount::query()->whereKey($mountId)->value('mount_path');

        return is_string($path) ? [$path] : [];
    }

    /** @param  array<string, mixed>  $payload */
    private function record(
        VersionPreview $preview,
        AnnouncementState $state,
        AnnouncementOutcome $outcome,
        array $payload,
    ): void {
        Audit::record(
            // A refused status check makes a posted comment a degraded announcement (RM-792, B18-18).
            action: ($outcome === AnnouncementOutcome::Posted || $outcome === AnnouncementOutcome::Updated) && ! isset($payload['status_check_refused'])
                ? 'preview.announced'
                : 'preview.announcement_degraded',
            actorType: ActorType::System,
            subjectType: 'version_preview',
            subjectId: $preview->id,
            organisationId: $preview->organisation_id,
            payload: [
                'state' => $state->value,
                'outcome' => $outcome->value,
                'number' => $preview->number,
            ] + $payload,
        );
    }

    /**
     * The provider's API dialect, or null for one that has none.
     *
     * 🛑 `generic` has none by design, not by omission: §8.3 defines it as
     * "a provider DocUp knows nothing about beyond the shape of its
     * webhook", so there is no API to post to. Reported as `unsupported`.
     */
    private static function dialectFor(Provider $provider): ?Dialect
    {
        return match ($provider) {
            Provider::GitHub, Provider::Gitea, Provider::Forgejo => new GitHubDialect,
            Provider::GitLab => new GitLabDialect,
            Provider::BitbucketCloud => new BitbucketCloudDialect,
            Provider::BitbucketServer => new BitbucketServerDialect,
            Provider::Generic => null,
        };
    }
}
