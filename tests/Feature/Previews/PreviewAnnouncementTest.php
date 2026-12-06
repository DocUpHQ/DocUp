<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Previews;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Composition\Components;
use App\Composition\Mounts;
use App\Credentials\CredentialKind;
use App\Credentials\CredentialVault;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\VersionPreview;
use App\Previews\Announce\AnnouncementOutcome;
use App\Previews\Announce\AnnouncementState;
use App\Previews\PreviewAnnouncer;
use App\Previews\PreviewRequest;
use App\Previews\PreviewVersions;
use App\Source\Provider;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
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
            'provider_repo_id' => (string) random_int(1000, 9999999),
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
