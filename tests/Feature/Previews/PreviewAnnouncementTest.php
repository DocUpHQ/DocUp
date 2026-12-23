<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Previews;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Builds\Jobs\RunBuild;
use App\Composition\Components;
use App\Composition\Mounts;
use App\Credentials\CredentialKind;
use App\Credentials\CredentialVault;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Models\BuildRequest;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\VersionPreview;
use App\Previews\Announce\AnnouncementOutcome;
use App\Previews\Announce\AnnouncementState;
use App\Previews\PreviewAnnouncer;
use App\Previews\PreviewFanout;
use App\Previews\PreviewProgress;
use App\Previews\PreviewRequest;
use App\Previews\PreviewVersions;
use App\Source\Provider;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Builds\UntrustedSourceTest;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * §8.20.5's status check and comment, and the clause that makes it hard.
 *
 * > "...degrading gracefully — **never failing a build** — when a
 * > provider's API rate limit is hit."
 *
 * 🛑 **The requirement is about a failure mode, so the tests are too.** The
 * happy path here is two HTTP calls and is almost impossible to get wrong.
 * What is easy to get wrong, and invisible once wrong, is what a 429 means,
 * what GitHub's 403 means, and whether a provider's refusal can reach the
 * build. Each of those gets a test; the happy path gets one.
 *
 * Through the **real** `HardenedEgressClient` with only the transport and
 * the resolver swapped, as `TwoRealmLoginTest` established: §8.3's scheme
 * allowlist, resolve-then-pin, port policy and redirect refusal all still
 * run, so this asserts that DocUp talks to a provider *through the hardened
 * path* rather than merely that it can build a JSON body.
 */
final class PreviewAnnouncementTest extends TestCase
{
    use DatabaseTransactions;

    private const string SHA = 'f00dcafef00dcafef00dcafef00dcafef00dcafe';

    private const string STATUS_URL = 'https://api.github.com/repos/acme/platform/statuses/'
        .self::SHA;

    private const string COMMENT_URL = 'https://api.github.com/repos/acme/platform/issues/41/comments';

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $base;

    private Repository $repository;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Announce Co',
            'slug' => 'announce-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->transport = new FakeTransport;

        $this->app->instance(Transport::class, $this->transport);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)
            ->stable('api.github.com', ['140.82.121.6']));

        $this->repository = $this->repositoryWithCredential();
        $this->project = $this->projectWithBase();
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** The happy path: a status check, then a comment, and the id is kept. */
    public function test_an_opened_preview_posts_a_status_and_a_comment(): void
    {
        $this->transport->json(self::STATUS_URL, ['state' => 'pending'], 201);
        $this->transport->json(self::COMMENT_URL, ['id' => 777], 201);

        $preview = $this->preview();

        $outcome = app(PreviewAnnouncer::class)->announce(
            $preview,
            $this->repository,
            AnnouncementState::Pending,
        );

        self::assertSame(AnnouncementOutcome::Posted, $outcome);
        self::assertSame(1, $this->transport->callsFor(self::STATUS_URL));
        self::assertSame(1, $this->transport->callsFor(self::COMMENT_URL));
        self::assertSame('777', $preview->refresh()->comment_external_ref);
    }

    /**
     * 🛑 RM-605 (§8.20.3): when one pull request previews in two projects,
     * each posts its status under its own key. Providers keep one status per
     * key, so the two overwrote each other and a failed preview went green.
     * One project alone keeps `docup/preview`.
     */
    public function test_a_pull_request_previewed_in_two_projects_gets_a_status_each(): void
    {
        $this->transport->json(self::STATUS_URL, ['state' => 'pending'], 201);
        $this->transport->json(self::COMMENT_URL, ['id' => 777], 201);
        $preview = $this->preview();

        app(PreviewAnnouncer::class)->announce($preview, $this->repository, AnnouncementState::Pending);
        self::assertSame('docup/preview', $this->sentContext(0));

        // The same pull request, previewed in a second project.
        $other = new Project;
        $other->forceFill(['id' => Uuid::v7(), 'organisation_id' => $this->organisation->id, 'slug' => 'other-'.bin2hex(random_bytes(3)), 'name' => 'Other', 'visibility' => 'public'])->save();
        $version = new ProjectVersion;
        $version->forceFill(['id' => Uuid::v7(), 'organisation_id' => $this->organisation->id, 'project_id' => $other->id, 'slug' => 'pr-41', 'language' => 'en', 'kind' => 'preview', 'visibility' => 'public'])->save();
        $preview->replicate()->forceFill(['id' => Uuid::v7(), 'project_id' => $other->id, 'project_version_id' => $version->id, 'comment_external_ref' => null])->save();

        app(PreviewAnnouncer::class)->announce($preview->refresh(), $this->repository, AnnouncementState::Pending);
        self::assertSame('docup/preview/acme', $this->sentContext(2), '🛑 two projects shared one status key');
    }

    /** The `context` of the status sent at this index of the transport's requests. */
    private function sentContext(int $index): string
    {
        $body = json_decode((string) $this->transport->requests[$index]['body'], true);

        return is_array($body) && is_string($body['context'] ?? null) ? $body['context'] : '';
    }

    /**
     * 🛑 The status check is sent **first**.
     *
     * It is the cheaper call, the one a reviewer's merge button reads, and
     * the one that must move on every push. If a rate limit stops the pair
     * after one of them, the status check is the half worth having — so the
     * ordering is asserted rather than left to whichever line came first.
     */
    public function test_the_status_check_precedes_the_comment(): void
    {
        $this->transport->json(self::STATUS_URL, [], 201);
        $this->transport->json(self::COMMENT_URL, ['id' => 1], 201);

        app(PreviewAnnouncer::class)->announce($this->preview(), $this->repository, AnnouncementState::Pending);

        self::assertSame(self::STATUS_URL, $this->transport->requests[0]['url']);
        self::assertSame(self::COMMENT_URL, $this->transport->requests[1]['url']);
    }

    /**
     * 🛑 A 429 degrades, and the comment is not attempted.
     *
     * Not attempted deliberately: a provider that has just said "too many
     * requests" is not the thing to send a second request to, and §8.20.5
     * asks for graceful degradation rather than for the same work twice.
     */
    public function test_a_rate_limited_status_degrades_and_stops(): void
    {
        $this->transport->raw(self::STATUS_URL, '{"message":"API rate limit exceeded"}', 429, [
            'retry-after' => ['60'],
        ]);
        $this->transport->json(self::COMMENT_URL, ['id' => 1], 201);

        $outcome = app(PreviewAnnouncer::class)->announce(
            $this->preview(),
            $this->repository,
            AnnouncementState::Pending,
        );

        self::assertSame(AnnouncementOutcome::RateLimited, $outcome);
        self::assertSame(0, $this->transport->callsFor(self::COMMENT_URL));
    }

    /**
     * 🛑 **GitHub's rate limit is a 403, not a 429**, and this is the test
     * that would have caught the obvious implementation.
     *
     * A primary or secondary limit arrives as `403` with
     * `x-ratelimit-remaining: 0`. Read as an authorisation failure — which
     * is what 403 means everywhere else — the operator is told their
     * credential was rejected and rotates a working token while the real
     * answer is "wait".
     */
    public function test_a_github_403_with_an_exhausted_quota_is_a_rate_limit(): void
    {
        $this->transport->raw(self::STATUS_URL, '{"message":"API rate limit exceeded"}', 403, [
            'x-ratelimit-remaining' => ['0'],
            'x-ratelimit-reset' => ['1797000000'],
        ]);

        $outcome = app(PreviewAnnouncer::class)->announce(
            $this->preview(),
            $this->repository,
            AnnouncementState::Pending,
        );

        self::assertSame(AnnouncementOutcome::RateLimited, $outcome);
    }

    /**
     * 🛑 And the inverse, which is what stops the fix above being too broad.
     *
     * A revoked token, or one without `repo:status`, is also a 403 — with
     * quota remaining and no retry hint. Classifying *that* as a rate limit
     * would mean a genuinely broken credential never reaches an operator,
     * which is the worse of the two mistakes: a rate limit clears itself and
     * a revoked token does not.
     */
    public function test_a_403_with_quota_remaining_is_a_refusal(): void
    {
        $this->transport->raw(self::STATUS_URL, '{"message":"Bad credentials"}', 403, [
            'x-ratelimit-remaining' => ['4999'],
        ]);
        $this->transport->raw(self::COMMENT_URL, '{"message":"Bad credentials"}', 403, [
            'x-ratelimit-remaining' => ['4999'],
        ]);

        $outcome = app(PreviewAnnouncer::class)->announce(
            $this->preview(),
            $this->repository,
            AnnouncementState::Pending,
        );

        self::assertSame(AnnouncementOutcome::Refused, $outcome);
    }

    /** A second announcement edits the comment it posted rather than adding one. */
    public function test_a_repoint_edits_the_existing_comment(): void
    {
        $this->transport->json(self::STATUS_URL, [], 201);
        $this->transport->json(self::COMMENT_URL, ['id' => 777], 201);

        $preview = $this->preview();
        $announcer = app(PreviewAnnouncer::class);

        $announcer->announce($preview, $this->repository, AnnouncementState::Pending);

        $edit = 'https://api.github.com/repos/acme/platform/issues/comments/777';
        $this->transport->json($edit, ['id' => 777], 200);

        $outcome = $announcer->announce($preview->refresh(), $this->repository, AnnouncementState::Ready);

        self::assertSame(AnnouncementOutcome::Updated, $outcome);
        self::assertSame(1, $this->transport->callsFor($edit));
        self::assertSame(
            1,
            $this->transport->callsFor(self::COMMENT_URL),
            'a second comment is never created once we hold an identifier',
        );
    }

    /**
     * 🛑 A refused status check is recorded as a degraded announcement, and
     * the comment is still posted. A token that could comment but not set
     * statuses left no check and an audit saying `preview.announced`
     * (RM-792, B18-18).
     */
    public function test_a_refused_status_check_is_recorded_even_when_the_comment_posts(): void
    {
        $this->transport->json(self::STATUS_URL, ['message' => 'Not Found'], 404);
        $this->transport->json(self::COMMENT_URL, ['id' => 778], 201);

        $preview = $this->preview();
        $outcome = app(PreviewAnnouncer::class)->announce($preview, $this->repository, AnnouncementState::Pending);

        self::assertSame(AnnouncementOutcome::Posted, $outcome);
        self::assertSame(1, $this->transport->callsFor(self::COMMENT_URL), 'the comment was not posted');

        $event = DB::table('audit_events')->where('subject_id', $preview->id)->orderByDesc('id')->first();
        self::assertNotNull($event);
        self::assertSame('preview.announcement_degraded', $event->action);
        self::assertSame(404, json_decode((string) $event->payload, true)['status_check_refused'] ?? null);
    }

    /**
     * 🛑 A deleted comment is posted again. Each push edited a comment that
     * was gone, recorded a refusal, and the link never came back (RM-792,
     * B18-19).
     */
    public function test_a_deleted_comment_is_posted_again(): void
    {
        $this->transport->json(self::STATUS_URL, [], 201);
        $this->transport->json(self::COMMENT_URL, ['id' => 777], 201);

        $preview = $this->preview();
        $announcer = app(PreviewAnnouncer::class);
        $announcer->announce($preview, $this->repository, AnnouncementState::Pending);

        $edit = 'https://api.github.com/repos/acme/platform/issues/comments/777';
        $this->transport->json($edit, ['message' => 'Not Found'], 404);
        $this->transport->json(self::COMMENT_URL, ['id' => 901], 201);

        $outcome = $announcer->announce($preview->refresh(), $this->repository, AnnouncementState::Ready);

        self::assertSame(AnnouncementOutcome::Posted, $outcome);
        self::assertSame(1, $this->transport->callsFor($edit));
        self::assertSame(2, $this->transport->callsFor(self::COMMENT_URL), 'exactly one new comment follows the refused edit');
        self::assertSame('901', (string) $preview->refresh()->comment_external_ref);
    }

    /**
     * 🛑 An egress refusal cannot reach the caller.
     *
     * No stub for the host at all, so `AddressGuard` refuses on an
     * unresolvable name — a real condition, not a contrived one: a
     * self-hosted provider behind a VPN the application container cannot
     * see. §8.20.5 says the build is not told, and the only way to be sure
     * is for `announce()` to have no path that throws.
     */
    public function test_an_egress_refusal_is_swallowed(): void
    {
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)
            ->unresolvable('api.github.com'));

        $outcome = app(PreviewAnnouncer::class)->announce(
            $this->preview(),
            $this->repository,
            AnnouncementState::Pending,
        );

        self::assertSame(AnnouncementOutcome::Refused, $outcome);
    }

    /**
     * A `generic` provider has no API to post to, by §8.3's design rather
     * than by omission — reported, and nothing is sent.
     */
    public function test_a_generic_provider_is_unsupported(): void
    {
        $this->repository->forceFill(['provider' => Provider::Generic->value])->save();

        $outcome = app(PreviewAnnouncer::class)->announce(
            $this->preview(),
            $this->repository->refresh(),
            AnnouncementState::Pending,
        );

        self::assertSame(AnnouncementOutcome::Unsupported, $outcome);
        self::assertSame([], $this->transport->requests);
    }

    /**
     * 🛑 A `deploy_key` is an SSH key and no provider API accepts one.
     *
     * Reported as `no_credential` with the kind in the audit payload, so an
     * operator sees why nothing was posted — rather than finding a silent
     * absence and assuming the feature is off.
     */
    public function test_a_deploy_key_is_not_a_usable_api_credential(): void
    {
        $credential = app(CredentialVault::class)->store(
            organisationId: $this->organisation->id,
            kind: CredentialKind::DeployKey,
            provider: Provider::GitHub,
            providerHost: 'github.com',
            displayName: 'deploy key',
            payload: ['private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nnot-a-real-key\n-----END OPENSSH PRIVATE KEY-----\n"],
            publicMaterial: 'ssh-ed25519 AAAA test',
        );

        $this->repository->forceFill(['credential_id' => $credential->id])->save();

        $outcome = app(PreviewAnnouncer::class)->announce(
            $this->preview(),
            $this->repository->refresh(),
            AnnouncementState::Pending,
        );

        self::assertSame(AnnouncementOutcome::NoCredential, $outcome);
        self::assertSame([], $this->transport->requests);

        // The kind says why nothing was posted (RM-792, B18-18).
        $event = DB::table('audit_events')->where('action', 'preview.announcement_degraded')->orderByDesc('id')->first();
        self::assertNotNull($event);
        self::assertSame('deploy_key', json_decode((string) $event->payload, true)['credential_kind'] ?? null);
    }

    /** With no credential at all, nothing is sent and nothing throws. */
    public function test_a_repository_without_a_credential_posts_nothing(): void
    {
        $this->repository->forceFill(['credential_id' => null])->save();

        $outcome = app(PreviewAnnouncer::class)->announce(
            $this->preview(),
            $this->repository->refresh(),
            AnnouncementState::Pending,
        );

        self::assertSame(AnnouncementOutcome::NoCredential, $outcome);
        self::assertSame([], $this->transport->requests);
    }

    /**
     * 🛑 The state is read from the version, not asserted by the caller.
     *
     * `published` is §8.8.4's pointer: false means the manifest has never
     * been flipped and the URL 404s, whatever the build's own record says.
     * An announcement that claimed `Ready` on an unpublished version would
     * put a dead link in a pull request.
     */
    public function test_the_state_follows_the_version_not_the_caller(): void
    {
        $preview = $this->preview();
        $announcer = app(PreviewAnnouncer::class);

        self::assertSame(AnnouncementState::Pending, $announcer->stateOf($preview));

        $version = ProjectVersion::query()->findOrFail($preview->project_version_id);
        $version->forceFill(['published' => true])->save();

        self::assertSame(AnnouncementState::Ready, $announcer->stateOf($preview->refresh()));

        $preview->forceFill(['state' => 'closed'])->save();

        self::assertSame(AnnouncementState::Removed, $announcer->stateOf($preview->refresh()));
    }

    /**
     * 🛑 §8.20.5's second half: the status check moves off `pending`.
     *
     * {@see PreviewFanout} announces at *delivery*, when the build has only
     * been enqueued, so `pending` is the honest state then. Round nine of
     * this phase shipped nothing that said otherwise, so `docup/preview` sat
     * at `pending` until the contributor pushed again — on a repository
     * where the check is required, a pull request that can never merge.
     * {@see PreviewProgress} is the hook, at
     * {@see RunBuild} rather than in the pipeline.
     */
    public function test_a_finished_preview_build_moves_the_status_to_success(): void
    {
        $preview = $this->preview();
        $version = $preview->version;

        self::assertInstanceOf(ProjectVersion::class, $version);

        // What the pipeline does on a successful publish (§8.8.4's flip).
        $version->forceFill(['published' => true])->save();

        $this->transport->json(self::STATUS_URL, [], 201);
        $this->transport->json(self::COMMENT_URL, ['id' => 9], 201);

        app(PreviewProgress::class)->announce($this->settled($version, 'completed'));

        self::assertSame(1, $this->transport->callsFor(self::STATUS_URL));
        self::assertStringContainsString(
            '"state":"success"',
            (string) $this->transport->requests[0]['body'],
            'a published preview must read `success`, not `pending`',
        );
    }

    /**
     * 🛑 And a failed build says so, rather than staying `pending`.
     *
     * `stateOf()` reads `published`, and an unpublished preview version is
     * `Pending` — right at delivery, wrong once the build has given up. Left
     * as `pending` a failed preview build is indistinguishable from a queued
     * one, so the contributor waits for something that already stopped.
     */
    public function test_a_failed_preview_build_moves_the_status_to_failure(): void
    {
        $preview = $this->preview();
        $version = $preview->version;

        self::assertInstanceOf(ProjectVersion::class, $version);

        $this->transport->json(self::STATUS_URL, [], 201);
        $this->transport->json(self::COMMENT_URL, ['id' => 9], 201);

        app(PreviewProgress::class)->announce($this->settled($version, 'failed'));

        self::assertStringContainsString(
            '"state":"failure"',
            (string) $this->transport->requests[0]['body'],
        );
    }

    /**
     * 🛑 A superseded build announces nothing, so the status cannot go
     * backwards.
     *
     * `superseded` and `skipped` both mean another build owns this version:
     * a newer push arrived, or §8.5.4's deduplication sent this request
     * away. That build announces when it settles. Posting here would write
     * `pending` over a `success` the newer build had already posted, and a
     * status check that goes backwards is one a reviewer learns to ignore.
     */
    public function test_a_superseded_preview_build_announces_nothing(): void
    {
        $preview = $this->preview();
        $version = $preview->version;

        self::assertInstanceOf(ProjectVersion::class, $version);

        app(PreviewProgress::class)->announce($this->settled($version, 'superseded'));

        self::assertSame([], $this->transport->requests);
    }

    /**
     * And an ordinary build announces nothing at all, which is almost every
     * build in the installation.
     *
     * Asserted because the hook is in the job every build passes through: a
     * version-kind check that was wrong would have DocUp posting status
     * checks on commits nobody asked about, with a credential.
     */
    public function test_an_ordinary_build_announces_nothing(): void
    {
        $this->preview();

        app(PreviewProgress::class)->announce($this->settled($this->base, 'completed'));

        self::assertSame([], $this->transport->requests);
    }

    /**
     * 🛑 And the job actually calls it.
     *
     * A structural assertion, which is normally the weaker choice and here
     * is the only honest one: `BuildPipeline` is `final` and this repository
     * keeps no mocking library, so `RunBuild::handle()` cannot be driven
     * without the sandbox. The four tests above exercise
     * {@see PreviewProgress} directly and every one of them would still pass
     * with nothing calling it — which is exactly the shape of the round-two
     * defect in this same phase, where `PreviewOutcome::wantsBuild()` had
     * existed since round one with no caller, leaving every preview a
     * hostname serving a 404 with a full green suite in front of it.
     *
     * The device is {@see UntrustedSourceTest}'s: assert against the
     * committed text, so a tidy-up cannot quietly undo the wiring.
     */
    public function test_the_build_job_announces_when_a_request_settles(): void
    {
        $source = file_get_contents(base_path('app/Builds/Jobs/RunBuild.php'));

        self::assertIsString($source);

        self::assertStringContainsString(
            'PreviewProgress $previews',
            $source,
            'the job must receive the announcer',
        );

        self::assertStringContainsString(
            '$previews->announce($request->refresh());',
            $source,
            'and call it after the pipeline has settled the request',
        );

        self::assertSame(
            1,
            preg_match(
                '/\$pipeline->run\(\$request\);\s*(?:\/\*.*?\*\/\s*)?\$previews->announce/s',
                $source,
            ),
            'the announcement must follow run(), or it reads the pre-build state',
        );
    }

    /** A build request for a version, already in a terminal state. */
    private function settled(ProjectVersion $version, string $state): BuildRequest
    {
        $request = new BuildRequest;
        $request->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'trigger' => 'webhook',
            'state' => $state,
            'payload_truncated' => false,
            'from_fork' => false,
        ])->save();

        return $request;
    }

    private function preview(): VersionPreview
    {
        $outcome = (new PreviewVersions)->openOrUpdate(
            $this->project,
            new PreviewRequest(
                repositoryId: $this->repository->id,
                provider: 'github',
                repositoryFullName: 'acme/platform',
                number: 41,
                headRef: 'feature/login',
                headSha: self::SHA,
                fromFork: false,
                baseRef: 'main',
            ),
            $this->base,
        );

        return $outcome->preview;
    }

    private function repositoryWithCredential(): Repository
    {
        $credential = app(CredentialVault::class)->store(
            organisationId: $this->organisation->id,
            kind: CredentialKind::PersonalAccessToken,
            provider: Provider::GitHub,
            providerHost: 'github.com',
            displayName: 'CI token',
            payload: ['token' => 'ghp_'.bin2hex(random_bytes(8))],
        );

        $repository = new Repository;
        $repository->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'provider' => 'github',
            'provider_host' => 'github.com',
            'clone_url' => 'https://github.com/acme/platform.git',
            'normalised_url' => 'https://github.com/acme/platform-'.bin2hex(random_bytes(3)),
            'default_branch' => 'main',
            'provider_repo_id' => (string) random_int(1000, PHP_INT_MAX),
            'credential_id' => $credential->id,
        ])->save();

        return $repository;
    }

    private function projectWithBase(): Project
    {
        $project = new Project;
        $project->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'slug' => 'acme',
            'name' => 'Acme',
            'visibility' => 'public',
        ])->save();

        $components = new Components;

        $component = $components->register(
            organisationId: $this->organisation->id,
            key: 'api-'.bin2hex(random_bytes(4)),
            name: 'API',
            minAccess: AccessLevel::Public,
        );
        $components->attachSource($component, $this->repository, 'docs/api');

        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'language' => 'en',
            'kind' => 'channel',
            'active' => true,
            'listed' => true,
            'published' => true,
            'visibility' => AccessLevel::Public->value,
        ])->save();

        $project->forceFill(['default_version_id' => $version->id])->save();

        (new Mounts)->attach($version, $component, mountPath: 'api', isPrimary: true);

        $this->base = $version;

        return $project;
    }
}
