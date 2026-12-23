<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Previews;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Builds\Jobs\RunBuild;
use App\Credentials\CredentialKind;
use App\Credentials\CredentialVault;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Models\BuildRequest;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\VersionPreview;
use App\Models\WebhookIntegration;
use App\Source\Provider;
use App\Support\Uuid;
use App\Webhooks\IntegrationSecrets;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\Support\RefusingTransport;
use Tests\TestCase;

/**
 * §8.20's pull-request path, end to end from a signed delivery (§8.20.3,
 * §8.20.5).
 *
 * 🛑 The half the unit tests cannot reach. `PreviewVersionTest` proves the
 * lifecycle, `PullRequestNormalisationTest` proves the five parsers, and
 * both pass against a `WebhookController` that never calls either — which
 * was exactly the state of this branch until this test existed. A
 * pull-request delivery arrived, found no pushes in the payload, and was
 * refused as an unsupported event; every provider's previews were "working"
 * in the sense that every piece worked alone.
 */
final class PreviewDeliveryTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * The head commit every delivery in this file carries.
     *
     * Named rather than repeated, because §8.20.5's status check is posted
     * *at* this commit — so the URL the announcement assertions expect and
     * the SHA the payload carries have to be the same string or the test
     * asserts nothing.
     */
    private const string HEAD_SHA = 'c0ffee1c0ffee2c0ffee3c0ffee4c0ffee5c0ffe';

    private Organisation $organisation;

    private Project $project;

    private Repository $repository;

    private ProjectVersion $version;

    private WebhookIntegration $integration;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Previews Co',
            'slug' => 'previews-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'docs-'.bin2hex(random_bytes(3)),
            'name' => 'Docs',
            'visibility' => 'public',
        ]);

        $this->repository = new Repository;
        $this->repository->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'provider' => 'github',
            'provider_host' => 'github.com',
            'clone_url' => 'https://github.com/docup/docs.git',
            'normalised_url' => 'https://github.com/docup/docs',
            'default_branch' => 'main',
            'provider_repo_id' => '4242',
            'webhook_state' => 'provisioned',
        ])->save();

        $this->version = $this->channel('main');
        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->attachComponent($this->version);

        [$integration, $secret] = IntegrationSecrets::make()->provision($this->repository);

        $this->integration = $integration;
        $this->secret = $secret->reveal();
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /**
     * 🛑 A signed `opened` delivery produces a preview version.
     *
     * The assertion that the wiring exists at all. Before it, this delivery
     * was answered `422 webhook.unsupported_event` — a pull-request payload
     * carries no pushes, and "no pushes" was the only shape the ingestor
     * could report.
     */
    public function test_an_opened_pull_request_produces_a_preview(): void
    {
        $this->deliver('opened')
            ->assertStatus(202)
            ->assertJson(['previews' => 1, 'declined' => 0, 'capped' => 0]);

        $preview = VersionPreview::query()->where('number', 41)->first();

        self::assertInstanceOf(VersionPreview::class, $preview);
        self::assertSame('open', $preview->state);
        self::assertSame($this->project->id, $preview->project_id);
        self::assertFalse($preview->from_fork);

        $version = ProjectVersion::query()->find($preview->project_version_id);

        self::assertInstanceOf(ProjectVersion::class, $version);
        self::assertSame('pr-41', $version->slug);
        self::assertSame('preview', $version->kind);
    }

    /**
     * 🛑 And the preview is **built**, or the URL §8.20.5 posts is a 404.
     *
     * `PreviewOutcome::wantsBuild()` existed from round one and nothing
     * called it, so a preview was an active version with
     * `published = false` — §8.8.4's pointer never flipped. Everything
     * looked right except the page.
     *
     * The build request's own assertion matters as much as the dispatch:
     * §8.5.10 decides credentials from the *version's* kind, so a preview
     * build that was enqueued but not classified untrusted would be the
     * §8.20.2 breach with a passing preview test in front of it.
     */
    public function test_an_opened_pull_request_enqueues_an_untrusted_build(): void
    {
        $this->deliver('opened')->assertStatus(202);

        Queue::assertPushed(RunBuild::class, 1);

        $preview = VersionPreview::query()->where('number', 41)->firstOrFail();

        /** @var BuildRequest $request */
        $request = BuildRequest::query()
            ->where('project_version_id', $preview->project_version_id)
            ->firstOrFail();

        self::assertSame('webhook', $request->trigger);
        self::assertTrue($request->untrustedSource(), '§8.5.10: a preview build is never trusted');
    }

    /**
     * 🛑 §8.20.5 reaches a provider from the delivery path.
     *
     * The announcer and the fanout both worked in isolation before this
     * assertion existed, which is the same shape as the gap round one left
     * between `PreviewVersions` and `WebhookIngestor`: two correct halves
     * and nothing joining them. So this asserts the join and not the halves
     * — the status URL carries the head commit, which is the only thing that
     * proves the announcement was built from *this* delivery.
     */
    public function test_a_delivery_announces_the_preview_to_the_provider(): void
    {
        $transport = $this->egressFake();

        $this->deliver('opened')->assertStatus(202);

        $status = 'https://api.github.com/repos/docup/docs/statuses/'.self::HEAD_SHA;

        self::assertSame(1, $transport->callsFor($status));
        self::assertSame(
            1,
            $transport->callsFor('https://api.github.com/repos/docup/docs/issues/41/comments'),
        );

        $preview = VersionPreview::query()->where('number', 41)->firstOrFail();

        self::assertSame('909', $preview->comment_external_ref);
    }

    /** And the closure tells the provider the preview is gone (§8.20.5). */
    public function test_a_closure_announces_the_removal(): void
    {
        $transport = $this->egressFake();

        $this->deliver('opened')->assertStatus(202);
        $this->deliver('closed')->assertStatus(202);

        /*
         * The edit, not a second comment: the identifier was stored by the
         * first announcement, so the closure updates in place.
         */
        self::assertSame(
            1,
            $transport->callsFor('https://api.github.com/repos/docup/docs/issues/comments/909'),
        );
    }

    /**
     * A credential and a stubbed network, for the two tests that assert
     * §8.20.5 reached a provider.
     *
     * 🛑 Only these two. Every other test in this file runs on
     * {@see RefusingTransport} from the base `TestCase`,
     * which is what proves the announcer makes **no** call when there is no
     * usable credential — a silent real request would otherwise be
     * indistinguishable from no request at all, because §8.20.5 requires
     * every failure to be swallowed.
     */
    private function egressFake(): FakeTransport
    {
        $credential = app(CredentialVault::class)->store(
            organisationId: $this->organisation->id,
            kind: CredentialKind::PersonalAccessToken,
            provider: Provider::GitHub,
            providerHost: 'github.com',
            displayName: 'CI token',
            payload: ['token' => 'ghp_'.bin2hex(random_bytes(8))],
        );

        $this->repository->forceFill(['credential_id' => $credential->id])->save();

        $transport = new FakeTransport;

        foreach ([self::HEAD_SHA, str_repeat('b', 40)] as $sha) {
            $transport->json('https://api.github.com/repos/docup/docs/statuses/'.$sha, [], 201);
        }

        $transport->json('https://api.github.com/repos/docup/docs/issues/41/comments', ['id' => 909], 201);
        $transport->json('https://api.github.com/repos/docup/docs/issues/comments/909', ['id' => 909], 200);

        $this->app->instance(Transport::class, $transport);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)
            ->stable('api.github.com', ['140.82.121.6']));

        return $transport;
    }

    /** A closure enqueues nothing: there is nothing left to build. */
    public function test_a_closure_enqueues_no_build(): void
    {
        $this->deliver('opened')->assertStatus(202);

        Queue::fake();

        $this->deliver('closed')->assertStatus(202);

        Queue::assertNothingPushed();
    }

    /** A push to the branch re-points the same preview rather than making a second. */
    public function test_a_synchronise_repoints_the_same_preview(): void
    {
        $this->deliver('opened')->assertStatus(202);
        $this->deliver('synchronize', sha: str_repeat('b', 40))->assertStatus(202);

        self::assertSame(1, VersionPreview::query()->where('number', 41)->count());

        $preview = VersionPreview::query()->where('number', 41)->firstOrFail();

        self::assertSame(str_repeat('b', 40), $preview->head_sha);
    }

    /**
     * 🛑 §8.20.4: closing the pull request expires the preview and starts
     * the seven-day artifact clock.
     */
    /**
     * 🛑 RM-587 (§8.20.4): a preview is found by its repository, not its
     * name. A renamed repository's `closed` carried the new name and closed
     * nothing, so the preview stayed on its public address for ever; and a
     * namesake on another host of the same provider closed it.
     */
    public function test_a_preview_is_found_by_its_repository_not_its_name(): void
    {
        $this->deliver('opened')->assertStatus(202);
        $preview = VersionPreview::query()->where('number', 41)->firstOrFail();
        self::assertSame($this->integration->repository_id, $preview->repository_id);

        // A namesake elsewhere does not find it.
        self::assertSame(0, VersionPreview::ofPullRequest(random_bytes(16), 'github', 'docup/docs', 41)->count());

        // Renamed at the provider: the closure carries the new name, and still closes it.
        $this->deliver('closed', fullName: 'docup/handbook')->assertStatus(202)->assertJson(['previews' => 1]);
        self::assertSame('closed', $preview->refresh()->state, '🛑 a renamed repository\'s preview was never closed');
    }

    public function test_closing_the_pull_request_closes_the_preview(): void
    {
        $this->deliver('opened')->assertStatus(202);
        $this->deliver('closed')->assertStatus(202)->assertJson(['previews' => 1]);

        $preview = VersionPreview::query()->where('number', 41)->firstOrFail();

        self::assertSame('closed', $preview->state);
        self::assertNotNull($preview->closed_at);
        self::assertNotNull($preview->artifacts_purge_after);
    }

    /**
     * 🛑 A `closed` for a pull request that never previewed is accepted and
     * acts on nothing.
     *
     * The ordinary case: almost every pull request in an installation is in
     * a repository that no project previews. An error here would fill the
     * provider's delivery list with red for correct behaviour.
     */
    public function test_a_closure_with_no_preview_is_accepted(): void
    {
        $this->deliver('closed')
            ->assertStatus(202)
            ->assertJson(['previews' => 0]);
    }

    /**
     * 🛑 §8.20.3's `none` declines, and the delivery still succeeds.
     *
     * Declined rather than refused, because the sender did nothing wrong and
     * the operator's setting is the whole reason.
     */
    public function test_a_project_whose_policy_is_none_declines(): void
    {
        $this->project->forceFill(['preview_policy' => 'none'])->save();

        $this->deliver('opened')
            ->assertStatus(202)
            ->assertJson(['previews' => 0, 'declined' => 1]);

        self::assertSame(0, VersionPreview::query()->count());
    }

    /**
     * 🛑 §8.20.3's cap: "one push to a shared component can otherwise
     * trigger previews in every consuming project."
     *
     * Six projects mount the same component; the cap is two. Four are capped
     * and the two that preview are the two the deterministic order reaches
     * first, so a re-delivery reaches the same two.
     */
    public function test_the_fanout_is_capped_per_pull_request(): void
    {
        $component = ComponentSource::query()
            ->where('repository_id', $this->repository->id)
            ->firstOrFail()
            ->component_id;

        $this->project->forceFill(['preview_fanout_cap' => 2])->save();

        for ($i = 0; $i < 5; $i++) {
            $sibling = Project::query()->create([
                'slug' => 'sibling-'.$i.'-'.bin2hex(random_bytes(3)),
                'name' => 'Sibling '.$i,
                'visibility' => 'public',
            ]);

            /*
             * forceFill, because `preview_fanout_cap` is guarded — and the
             * first version of this test passed `2` to `create()`, which
             * silently kept the column's default of 5 and produced five
             * previews where it asserted two. A mass-assignment guard that
             * drops a value is invisible from the write side.
             */
            $sibling->forceFill(['preview_fanout_cap' => 2])->save();

            $version = $this->channel('main', $sibling);
            $sibling->forceFill(['default_version_id' => $version->id])->save();

            $this->mount($version, $component);
        }

        $this->deliver('opened')
            ->assertStatus(202)
            ->assertJson(['previews' => 2, 'capped' => 4]);

        self::assertSame(2, VersionPreview::query()->count());

        $first = VersionPreview::query()->orderBy('id')->pluck('project_id')->all();

        VersionPreview::query()->delete();

        $this->deliver('opened', delivery: 'second-attempt')->assertJson(['previews' => 2]);

        self::assertSame(
            $first,
            VersionPreview::query()->orderBy('id')->pluck('project_id')->all(),
            'a re-delivery must reach the same projects, or which project previews depends on timing',
        );
    }

    /**
     * 🛑 One project's refused preview does not stop the next project's. The
     * refusal escaped the loop, so a `pr-41` deleted in the first project
     * left every later project on the previous commit (RM-792, B18-13).
     */
    public function test_one_projects_refusal_does_not_stop_the_next_projects_preview(): void
    {
        $component = ComponentSource::query()->where('repository_id', $this->repository->id)->firstOrFail()->component_id;
        $sibling = Project::query()->create(['slug' => 'sibling-'.bin2hex(random_bytes(3)), 'name' => 'Sibling', 'visibility' => 'public']);
        $version = $this->channel('main', $sibling);
        $sibling->forceFill(['default_version_id' => $version->id])->save();
        $this->mount($version, $component);

        $this->deliver('opened')->assertStatus(202)->assertJson(['previews' => 2]);

        $previews = VersionPreview::query()->orderBy('id')->get();
        self::assertCount(2, $previews);

        // The first project's preview version is deleted underneath it.
        ProjectVersion::query()->whereKey($previews[0]->project_version_id)->firstOrFail()->delete();

        $moved = str_repeat('c', 40);
        $this->deliver('synchronize', sha: $moved, delivery: 'after-delete')
            ->assertStatus(202)
            ->assertJson(['previews' => 1, 'failed' => ['preview.version_vanished']]);

        self::assertSame($moved, $previews[1]->refresh()->head_sha, 'the second project stayed on the previous commit');
    }

    /**
     * 🛑 A pull-request payload whose repository is not this integration's is
     * refused, exactly as a push is.
     *
     * The same check, deliberately the same method — §8.20.2's containment
     * rests on a preview belonging to the repository whose integration
     * authenticated the delivery.
     */
    public function test_a_pull_request_naming_another_repository_is_refused(): void
    {
        $this->deliver('opened', repositoryId: '9999')
            ->assertStatus(401)
            ->assertJson(['error' => 'webhook.repository_mismatch']);

        self::assertSame(0, VersionPreview::query()->count());
    }

    /**
     * 🛑 An incomplete payload is accepted and acts on nothing.
     *
     * 202 rather than 4xx because a provider that omits a field has not
     * forged anything, and a preview pinned to the empty string would clone
     * the base's mounts and re-pin one of them to nothing.
     */
    public function test_an_unactionable_delivery_is_accepted_and_does_nothing(): void
    {
        $this->deliver('opened', sha: '')
            ->assertStatus(202)
            ->assertJson(['previews' => 0, 'refused' => 'unactionable_delivery']);

        self::assertSame(0, VersionPreview::query()->count());
    }

    /**
     * Post a signed GitHub `pull_request` delivery.
     *
     * @return TestResponse<Response>
     */
    private function deliver(
        string $action,
        string $sha = self::HEAD_SHA,
        string $repositoryId = '4242',
        string $delivery = 'pr-delivery',
        int $number = 41,
        string $fullName = 'docup/docs',
    ): TestResponse {
        $body = json_encode([
            'action' => $action,
            'number' => $number,
            'pull_request' => [
                'title' => 'Add the login page',
                'head' => [
                    'ref' => 'feature/login',
                    'sha' => $sha,
                    'repo' => ['id' => $repositoryId, 'fork' => false],
                ],
                'base' => ['ref' => 'main'],
            ],
            'repository' => ['id' => $repositoryId, 'full_name' => $fullName],
        ], JSON_THROW_ON_ERROR);

        /** @var array<array-key, mixed> $decoded */
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        return $this->postJson('/_/webhook/'.Uuid::toText($this->integration->id), $decoded, [
            'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, $this->secret),
            'X-GitHub-Delivery' => $delivery.'-'.$action.'-'.bin2hex(random_bytes(4)),
            'X-GitHub-Event' => 'pull_request',
        ]);
    }

    private function channel(string $slug, ?Project $project = null): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => ($project ?? $this->project)->id,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => 'en',
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => AccessLevel::Public->value,
            'ref_name' => $slug,
            'ref_kind' => 'branch',
            'ref_commit_sha' => str_repeat('0', 40),
        ])->save();

        return $version;
    }

    private function attachComponent(ProjectVersion $version): void
    {
        $component = new Component;
        $component->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'key' => 'docs-'.bin2hex(random_bytes(3)),
            'name' => 'Docs',
            'min_access' => AccessLevel::Public->value,
        ])->save();

        $source = new ComponentSource;
        $source->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'component_id' => $component->id,
            'repository_id' => $this->repository->id,
            'source_path' => '',
            'module' => 'ROOT',
            'priority' => 0,
            'state' => 'active',
        ])->save();

        $this->mount($version, $component->id);
    }

    private function mount(ProjectVersion $version, string $componentId): void
    {
        $mount = new ComponentMount;
        $mount->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $componentId,
            'mount_path' => '/',
            'selector_kind' => 'pinned_ref',
            'selector_value' => 'main',
            'is_required' => true,
            'is_primary' => true,
            'min_access_snapshot' => AccessLevel::Public->value,
        ])->save();
    }
}
