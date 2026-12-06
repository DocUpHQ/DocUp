<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Source\Provider;
use App\Webhooks\DeliveryHeaders;
use App\Webhooks\ProviderProfile;
use App\Webhooks\PullRequestAction;
use App\Webhooks\PullRequestEvent;
use Tests\TestCase;

/**
 * §8.20.5's pull-request normalisation, per provider.
 *
 * The twin of {@see PayloadNormalisationTest}, and it exists for a sharper
 * reason. A push adapter that reads the wrong field produces no build, which
 * somebody notices. A pull-request adapter that reads the wrong field
 * produces **no preview**, which looks exactly like "previews are not
 * configured for this repository" — so each divergence below is asserted
 * against the shape the provider documents, and named.
 *
 * Three of the five diverge in ways that are invisible until they are wrong:
 *
 *   - **GitLab** sends one `update` action for a push, a retitle, a label and
 *     a reviewer change, distinguished only by `oldrev`.
 *   - **Bitbucket Cloud** abbreviates the head commit to 12 characters in
 *     pull-request payloads while sending 40 in push payloads.
 *   - **Bitbucket Server** puts the repository under `pullRequest.toRef`
 *     with no top-level `repository` at all, and spells "the source branch
 *     moved" as its own event key rather than as an action.
 *
 * Payload field paths were read from each provider's own published payload
 * documentation on 2026-12-04; the shapes here are trimmed to what DocUp
 * reads.
 */
final class PullRequestNormalisationTest extends TestCase
{
    /** 39 characters, so that each provider's shape below appends its own fortieth. */
    private const string SHA = 'c0ffee1c0ffee2c0ffee3c0ffee4c0ffee5c0ff';

    /* ---------------------------------------------------------------- GitHub */

    public function test_github_opened_normalises(): void
    {
        $event = $this->parse(Provider::GitHub, 'pull_request', $this->github());

        self::assertInstanceOf(PullRequestEvent::class, $event);
        self::assertSame(PullRequestAction::Opened, $event->action);
        self::assertSame('4242', $event->repositoryIdentifier);
        self::assertSame('acme/platform', $event->repositoryFullName);
        self::assertSame(41, $event->number);
        self::assertSame('feature/login', $event->headRef);
        self::assertSame(self::SHA.'f', $event->headSha);
        self::assertSame('main', $event->baseRef);
        self::assertSame('Add the login page', $event->title);
        self::assertFalse($event->fromFork, 'head and base are the same repository');
        self::assertTrue($event->isActionable());
    }

    public function test_github_synchronize_is_spelled_without_a_d(): void
    {
        $event = $this->parse(Provider::GitHub, 'pull_request', $this->github(['action' => 'synchronize']));

        self::assertSame(PullRequestAction::Synchronised, $event?->action);

        /*
         * 🛑 Gitea's spelling, sent as GitHub. Not guessed at: a payload
         * using another provider's vocabulary is a payload whose shape we
         * cannot rely on anywhere else either.
         */
        self::assertNull(
            $this->parse(Provider::GitHub, 'pull_request', $this->github(['action' => 'synchronized'])),
        );
    }

    /**
     * 🛑 The actions that must do nothing — the majority of what GitHub sends.
     *
     * If any of these mapped to Synchronised, §8.20.3's per-pull-request cap
     * would be spent on label changes and a reviewer would watch the preview
     * rebuild while nothing about the code moved.
     */
    public function test_github_non_code_actions_are_ignored(): void
    {
        foreach (['edited', 'labeled', 'unlabeled', 'assigned', 'review_requested', 'ready_for_review', 'converted_to_draft'] as $action) {
            self::assertNull(
                $this->parse(Provider::GitHub, 'pull_request', $this->github(['action' => $action])),
                "GitHub's `{$action}` must not move a preview",
            );
        }
    }

    /**
     * 🛑 §8.20.2, both of GitHub's signals, and the stricter winning.
     */
    public function test_github_decides_fork_from_either_signal(): void
    {
        /* The flag alone, with matching ids — a fork inside the same organisation. */
        $flagged = $this->github();
        $flagged['pull_request']['head']['repo']['fork'] = true;

        self::assertTrue($this->parse(Provider::GitHub, 'pull_request', $flagged)?->fromFork);

        /* The ids alone, with the flag absent. */
        $elsewhere = $this->github();
        unset($elsewhere['pull_request']['head']['repo']['fork']);
        $elsewhere['pull_request']['head']['repo']['id'] = 9999;

        self::assertTrue($this->parse(Provider::GitHub, 'pull_request', $elsewhere)?->fromFork);
    }

    /**
     * 🛑 Unknown means fork. GitHub omits `head.repo` when the fork has been
     * deleted between the push and the delivery — which is precisely the
     * delivery that must not receive credentials.
     */
    public function test_github_treats_a_missing_head_repository_as_a_fork(): void
    {
        $payload = $this->github();
        unset($payload['pull_request']['head']['repo']);

        self::assertTrue($this->parse(Provider::GitHub, 'pull_request', $payload)?->fromFork);
    }

    /**
     * 🛑 The base repository, never the head.
     *
     * On a fork pull request the head repository belongs to the contributor.
     * Keying the preview on it would resolve to a repository this
     * installation does not track — or, if the fork is itself attached, to
     * somebody else's project.
     */
    public function test_github_identifies_the_base_repository(): void
    {
        $payload = $this->github();
        $payload['pull_request']['head']['repo']['id'] = 9999;

        self::assertSame('4242', $this->parse(Provider::GitHub, 'pull_request', $payload)?->repositoryIdentifier);
    }

    /* ---------------------------------------------------------------- GitLab */

    /**
     * 🛑 The divergence that costs the most to get wrong.
     *
     * GitLab sends `update` for a label, a title, a reviewer, a draft toggle
     * and a push. `object_attributes.oldrev` is present "only ... for the
     * update action when there are actual code changes", and it is the only
     * thing separating a rebuild from a no-op.
     */
    public function test_gitlab_update_is_a_synchronise_only_when_code_moved(): void
    {
        $cosmetic = $this->gitlab(['action' => 'update']);

        self::assertNull(
            $this->parse(Provider::GitLab, 'Merge Request Hook', $cosmetic),
            'a label or title change must not rebuild the preview',
        );

        $pushed = $this->gitlab(['action' => 'update', 'oldrev' => str_repeat('9', 40)]);

        self::assertSame(
            PullRequestAction::Synchronised,
            $this->parse(Provider::GitLab, 'Merge Request Hook', $pushed)?->action,
        );
    }

    /**
     * 🛑 `iid`, not `id`.
     *
     * `object_attributes.id` is GitLab's installation-wide merge request id.
     * Using it would give every project a different, enormous and unstable
     * preview slug, and §8.20.1's `pr-<number>` would stop matching what a
     * reader sees on the merge request.
     */
    public function test_gitlab_numbers_the_preview_by_iid(): void
    {
        $event = $this->parse(Provider::GitLab, 'Merge Request Hook', $this->gitlab());

        self::assertInstanceOf(PullRequestEvent::class, $event);
        self::assertSame(41, $event->number, 'the per-project iid, not the global id');
        self::assertSame('acme/platform', $event->repositoryFullName);
        self::assertSame('99', $event->repositoryIdentifier, 'the target project');
        self::assertSame('feature/login', $event->headRef);
        self::assertSame(self::SHA.'a', $event->headSha);
    }

    public function test_gitlab_merge_and_close_both_close(): void
    {
        foreach (['close', 'merge'] as $action) {
            self::assertSame(
                PullRequestAction::Closed,
                $this->parse(Provider::GitLab, 'Merge Request Hook', $this->gitlab(['action' => $action]))?->action,
                "GitLab's `{$action}` must expire the preview (§8.20.4)",
            );
        }
    }

    /** Approvals say nothing about code and must not rebuild. */
    public function test_gitlab_approval_actions_are_ignored(): void
    {
        foreach (['approval', 'approved', 'unapproval', 'unapproved'] as $action) {
            self::assertNull(
                $this->parse(Provider::GitLab, 'Merge Request Hook', $this->gitlab(['action' => $action])),
            );
        }
    }

    /** 🛑 §8.20.2, and GitLab's merge-request hook has no fork flag at all. */
    public function test_gitlab_decides_fork_by_comparing_project_ids(): void
    {
        $same = $this->parse(Provider::GitLab, 'Merge Request Hook', $this->gitlab());
        self::assertFalse($same?->fromFork);

        $fork = $this->parse(
            Provider::GitLab,
            'Merge Request Hook',
            $this->gitlab(['source_project_id' => 1234]),
        );
        self::assertTrue($fork?->fromFork);
    }

    /* ----------------------------------------------------------------- Gitea */

    /** 🛑 Gitea and Forgejo spell it `synchronized`, with the `d`. */
    public function test_gitea_synchronized_is_spelled_with_a_d(): void
    {
        $event = $this->parse(Provider::Gitea, 'pull_request', $this->gitea(['action' => 'synchronized']));

        self::assertInstanceOf(PullRequestEvent::class, $event);
        self::assertSame(PullRequestAction::Synchronised, $event->action);
        self::assertSame(41, $event->number);
        self::assertSame('feature/login', $event->headRef);
        self::assertFalse($event->fromFork);
    }

    public function test_gitea_has_one_fork_signal_and_a_missing_one_means_fork(): void
    {
        $payload = $this->gitea();
        unset($payload['pull_request']['head']['repo']);

        self::assertTrue($this->parse(Provider::Gitea, 'pull_request', $payload)?->fromFork);
    }

    /**
     * 🛑 Gitea alone can delete a pull request, and a deletion is terminal.
     *
     * `PullRequestPayload.Action` is typed `HookIssueAction`, whose cases
     * include `HookIssueDeleted = "deleted"`, and `notifyIssueDelete` sends
     * `HookEventPullRequest` with that action when the issue is a pull
     * request (go-gitea v1.25.0, `modules/structs/hook.go` and
     * `services/webhook/notifier.go`, read 2026-12-06).
     *
     * Left unmapped it normalised to null, and the consequence is not a
     * missing feature but a preview that never ends: no further event can
     * arrive for a pull request that no longer exists, so §8.20.4's
     * seven-day retention would never start and the preview would stand
     * until someone deleted the project.
     */
    public function test_gitea_deletes_a_pull_request_and_that_closes_the_preview(): void
    {
        $event = $this->parse(Provider::Gitea, 'pull_request', $this->gitea(['action' => 'deleted']));

        self::assertInstanceOf(PullRequestEvent::class, $event);
        self::assertSame(PullRequestAction::Closed, $event->action);
        self::assertFalse($event->action->opensPreview());
        self::assertTrue($event->isActionable(), 'a closure needs no commit to act on');
    }

    /** Gitea's cosmetic actions stay ignored; only `deleted` was added. */
    public function test_gitea_still_ignores_its_cosmetic_actions(): void
    {
        foreach (['label_updated', 'assigned', 'milestoned', 'reviewed', 'edited'] as $action) {
            self::assertNull(
                $this->parse(Provider::Gitea, 'pull_request', $this->gitea(['action' => $action])),
                "`{$action}` changes no documentation and must not move a preview",
            );
        }
    }

    /* ------------------------------------------------------- Bitbucket Cloud */

    /**
     * 🛑 Twelve hex characters, and the delivery is still actionable.
     *
     * Atlassian's event-payload page shows 40-character hashes in every
     * `repo:push` example and 12-character hashes in the pull-request
     * entity. A 40-only check would have discarded every Bitbucket Cloud
     * pull-request delivery as malformed — and because an unactionable
     * delivery is answered 202 by design, nothing would have been recorded
     * against the provider that stopped working.
     */
    public function test_bitbucket_cloud_sends_an_abbreviated_head_commit(): void
    {
        $event = $this->parse(Provider::BitbucketCloud, 'pullrequest:created', $this->bitbucketCloud());

        self::assertInstanceOf(PullRequestEvent::class, $event);
        self::assertSame('d3022fc0ca3d', $event->headSha);
        self::assertSame(12, strlen($event->headSha));
        self::assertTrue(
            $event->isActionable(),
            'an abbreviated head commit must not make the delivery unactionable',
        );

        self::assertSame('{repo-uuid}', $event->repositoryIdentifier);
        self::assertSame('acme/platform', $event->repositoryFullName);
        self::assertSame(41, $event->number);
        self::assertSame('feature/login', $event->headRef);
        self::assertSame('main', $event->baseRef);
        self::assertFalse($event->fromFork);
    }

    public function test_bitbucket_cloud_closes_on_fulfilled_and_rejected(): void
    {
        foreach (['pullrequest:fulfilled', 'pullrequest:rejected'] as $key) {
            self::assertSame(
                PullRequestAction::Closed,
                $this->parse(Provider::BitbucketCloud, $key, $this->bitbucketCloud())?->action,
            );
        }

        self::assertNull(
            $this->parse(Provider::BitbucketCloud, 'pullrequest:approved', $this->bitbucketCloud()),
        );
    }

    public function test_bitbucket_cloud_decides_fork_by_repository_uuid(): void
    {
        $payload = $this->bitbucketCloud();
        $payload['pullrequest']['source']['repository']['uuid'] = '{other-uuid}';

        self::assertTrue($this->parse(Provider::BitbucketCloud, 'pullrequest:created', $payload)?->fromFork);
    }

    /* ------------------------------------------------------ Bitbucket Server */

    /**
     * 🛑 `pr:from_ref_updated` is the synchronise, and `pr:modified` is not.
     *
     * Bitbucket Server sends `pr:modified` for a changed title, description
     * or target branch, and never for a push to the source branch. An
     * adapter that mapped `pr:modified` would rebuild on every retitle; one
     * that mapped only `pr:modified` would never rebuild on a push.
     */
    public function test_bitbucket_server_distinguishes_a_moved_source_branch(): void
    {
        self::assertSame(
            PullRequestAction::Synchronised,
            $this->parse(Provider::BitbucketServer, 'pr:from_ref_updated', $this->bitbucketServer())?->action,
        );

        self::assertNull(
            $this->parse(Provider::BitbucketServer, 'pr:modified', $this->bitbucketServer()),
            'a retitle must not rebuild the preview',
        );
    }

    /**
     * 🛑 There is no top-level `repository` on a `pr:*` payload.
     *
     * It arrives nested twice, and only `toRef` is the destination. Reading
     * `fromRef` by habit would key every fork pull request's preview on the
     * contributor's own repository.
     */
    public function test_bitbucket_server_reads_the_destination_repository(): void
    {
        $payload = $this->bitbucketServer();
        $payload['pullRequest']['fromRef']['repository']['id'] = 9999;
        $payload['pullRequest']['fromRef']['repository']['slug'] = 'fork';

        $event = $this->parse(Provider::BitbucketServer, 'pr:opened', $payload);

        self::assertInstanceOf(PullRequestEvent::class, $event);
        self::assertSame('84', $event->repositoryIdentifier, 'toRef, not fromRef');
        self::assertSame('PROJ/platform', $event->repositoryFullName);
        self::assertTrue($event->fromFork);
    }

    public function test_bitbucket_server_normalises_the_whole_shape(): void
    {
        $event = $this->parse(Provider::BitbucketServer, 'pr:opened', $this->bitbucketServer());

        self::assertInstanceOf(PullRequestEvent::class, $event);
        self::assertSame(41, $event->number);
        self::assertSame('feature/login', $event->headRef, 'displayId, not the full refs/heads path');
        self::assertSame(self::SHA.'b', $event->headSha);
        self::assertSame('main', $event->baseRef);
        self::assertFalse($event->fromFork);
    }

    public function test_bitbucket_server_falls_back_to_the_body_event_key(): void
    {
        $payload = $this->bitbucketServer();
        $payload['eventKey'] = 'pr:merged';

        self::assertSame(
            PullRequestAction::Closed,
            $this->parse(Provider::BitbucketServer, null, $payload)?->action,
        );
    }

    /* ---------------------------------------------------------------- Generic */

    /**
     * 🛑 §8.20.2's default on DocUp's own contract: absent means fork.
     *
     * `Untrusted::bool()` cannot tell an absent key from a false one, and
     * here the difference is the repository's credentials. Only a literal
     * JSON `false` opts out — a typo, an omission or the *string* `"false"`
     * gets a credential-free build, which fails visibly rather than leaking.
     */
    public function test_the_generic_contract_defaults_to_fork(): void
    {
        $absent = $this->parse(Provider::Generic, 'pull_request', $this->generic());
        self::assertTrue($absent?->fromFork, 'an omitted from_fork must not grant credentials');

        $stringly = $this->parse(Provider::Generic, 'pull_request', $this->generic(['from_fork' => 'false']));
        self::assertTrue($stringly?->fromFork, 'the string "false" is not a declaration');

        $declared = $this->parse(Provider::Generic, 'pull_request', $this->generic(['from_fork' => false]));
        self::assertFalse($declared?->fromFork, 'a literal JSON false is the only opt-out');
    }

    /**
     * 🛑 `full_name` is required by the generic contract, and the docblock
     * said "optional" until a review noticed the code disagreed.
     *
     * This adapter returns a null `repositoryIdentifier` by design — a
     * generic sender has no id this installation would recognise — so the
     * full name is the only thing the caller can resolve a repository
     * against. A delivery without one is dropped by `isActionable()`,
     * including a `closed`, which would leave a preview standing. Either
     * the contract says required or the implementation stops discarding
     * it; this is the test for the branch that was chosen.
     */
    public function test_the_generic_contract_requires_a_repository_name(): void
    {
        $payload = $this->generic();
        unset($payload['full_name']);

        $event = $this->parse(Provider::Generic, 'pull_request', $payload);

        self::assertInstanceOf(PullRequestEvent::class, $event);
        self::assertSame('', $event->repositoryFullName);
        self::assertFalse(
            $event->isActionable(),
            'a delivery the implementation discards must not be documented as accepted',
        );

        $closing = $this->parse(Provider::Generic, 'pull_request', ['action' => 'closed'] + $payload);

        self::assertFalse(
            $closing?->isActionable(),
            'and the same holds for a closure, which is how a preview would be left standing',
        );
    }

    public function test_the_generic_contract_accepts_three_spellings_of_synchronise(): void
    {
        foreach (['synchronised', 'synchronize', 'synchronized'] as $spelling) {
            self::assertSame(
                PullRequestAction::Synchronised,
                $this->parse(Provider::Generic, 'pull_request', $this->generic(['action' => $spelling]))?->action,
                "DocUp's own contract must accept `{$spelling}`",
            );
        }
    }

    /* ------------------------------------------------------------ Both paths */

    /**
     * 🛑 The two parsing paths never cross.
     *
     * One URL receives both, and the adapters answer "not mine" rather than
     * guessing: a push must not produce a preview, and a pull request must
     * not produce a build of its own. Asserted for every provider, because
     * the shapes share enough field names — `repository`, `ref`, `title` —
     * for one to half-parse as the other.
     *
     * 🛑 A real push **payload** rather than only a push event name, because
     * the providers do not agree on which of the two is authoritative.
     * GitLab's adapter reads `object_kind` from the body and ignores the
     * header on both paths — its `X-Gitlab-Event` is a display name
     * ("Merge Request Hook"), so the body is the only stable discriminator.
     * The first version of this test passed GitLab a merge-request body
     * under a push header and expected null, which asserted a rule GitLab
     * does not follow anywhere, in either direction.
     */
    public function test_a_push_is_never_a_pull_request_and_the_reverse(): void
    {
        $cases = [
            [Provider::GitHub, 'push', 'pull_request', $this->github(), $this->push()],
            [Provider::GitLab, 'Push Hook', 'Merge Request Hook', $this->gitlab(), ['object_kind' => 'push'] + $this->push()],
            [Provider::Gitea, 'push', 'pull_request', $this->gitea(), $this->push()],
            [Provider::BitbucketCloud, 'repo:push', 'pullrequest:created', $this->bitbucketCloud(), $this->push()],
            [Provider::BitbucketServer, 'repo:refs_changed', 'pr:opened', $this->bitbucketServer(), $this->push()],
            [Provider::Generic, 'push', 'pull_request', $this->generic(), $this->push()],
        ];

        foreach ($cases as [$provider, $pushEvent, $prEvent, $prPayload, $pushPayload]) {
            self::assertNull(
                $this->parse($provider, $pushEvent, $pushPayload),
                $provider->value.': a push must not yield a pull request',
            );

            self::assertSame(
                [],
                ProviderProfile::for($provider)->parser->parse($prPayload, $prEvent, new DeliveryHeaders([])),
                $provider->value.': a pull-request payload must not yield a push',
            );
        }
    }

    /**
     * A push payload with nothing pull-request-shaped in it.
     *
     * @return array<string, mixed>
     */
    private function push(): array
    {
        return [
            'ref' => 'refs/heads/main',
            'after' => self::SHA.'0',
            'repository' => ['id' => 4242, 'uuid' => '{repo-uuid}', 'full_name' => 'acme/platform'],
            'commits' => [['id' => self::SHA.'0', 'message' => 'docs: a change']],
        ];
    }

    /* ----------------------------------------------------------------- Shapes */

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function github(array $overrides = []): array
    {
        return array_merge([
            'action' => 'opened',
            'number' => 41,
            'repository' => ['id' => 4242, 'full_name' => 'acme/platform'],
            'pull_request' => [
                'title' => 'Add the login page',
                'head' => [
                    'ref' => 'feature/login',
                    'sha' => self::SHA.'f',
                    'repo' => ['id' => 4242, 'fork' => false],
                ],
                'base' => ['ref' => 'main'],
            ],
        ], $overrides);
    }

    /**
     * `object_attributes` overrides are merged into the attributes, which is
     * where every interesting GitLab field lives.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function gitlab(array $attributes = []): array
    {
        return [
            'object_kind' => 'merge_request',
            'event_type' => 'merge_request',
            'project' => ['id' => 99, 'path_with_namespace' => 'acme/platform'],
            'object_attributes' => array_merge([
                'action' => 'open',
                'id' => 123456,
                'iid' => 41,
                'title' => 'Add the login page',
                'source_branch' => 'feature/login',
                'target_branch' => 'main',
                'source_project_id' => 99,
                'target_project_id' => 99,
                'last_commit' => ['id' => self::SHA.'a'],
            ], $attributes),
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function gitea(array $overrides = []): array
    {
        return array_merge([
            'action' => 'opened',
            'number' => 41,
            'repository' => ['id' => 7, 'full_name' => 'acme/platform'],
            'pull_request' => [
                'number' => 41,
                'title' => 'Add the login page',
                'head' => ['ref' => 'feature/login', 'sha' => self::SHA.'c', 'repo' => ['id' => 7]],
                'base' => ['ref' => 'main'],
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function bitbucketCloud(array $overrides = []): array
    {
        return array_merge([
            'repository' => ['uuid' => '{repo-uuid}', 'full_name' => 'acme/platform'],
            'pullrequest' => [
                'id' => 41,
                'title' => 'Add the login page',
                'source' => [
                    'branch' => ['name' => 'feature/login'],
                    /* 🛑 Twelve characters, exactly as Atlassian documents it. */
                    'commit' => ['hash' => 'd3022fc0ca3d'],
                    'repository' => ['uuid' => '{repo-uuid}'],
                ],
                'destination' => [
                    'branch' => ['name' => 'main'],
                    'commit' => ['hash' => 'ce5965ddd289'],
                    'repository' => ['uuid' => '{repo-uuid}'],
                ],
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function bitbucketServer(array $overrides = []): array
    {
        $repository = [
            'slug' => 'platform',
            'id' => 84,
            'project' => ['key' => 'PROJ', 'id' => 84],
        ];

        return array_merge([
            'pullRequest' => [
                'id' => 41,
                'title' => 'Add the login page',
                'state' => 'OPEN',
                'fromRef' => [
                    'id' => 'refs/heads/feature/login',
                    'displayId' => 'feature/login',
                    'latestCommit' => self::SHA.'b',
                    'repository' => $repository,
                ],
                'toRef' => [
                    'id' => 'refs/heads/main',
                    'displayId' => 'main',
                    'latestCommit' => self::SHA.'d',
                    'repository' => $repository,
                ],
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function generic(array $overrides = []): array
    {
        return array_merge([
            'event' => 'pull_request',
            'action' => 'opened',
            'number' => 41,
            'full_name' => 'acme/platform',
            'head_ref' => 'feature/login',
            'head_sha' => self::SHA.'e',
            'base_ref' => 'main',
        ], $overrides);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    private function parse(Provider $provider, ?string $event, array $payload, array $headers = []): ?PullRequestEvent
    {
        return ProviderProfile::for($provider)->parser->parsePullRequest(
            $payload,
            $event,
            new DeliveryHeaders($headers),
        );
    }
}
