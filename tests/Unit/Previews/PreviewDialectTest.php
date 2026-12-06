<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Previews;

use App\Credentials\SecretString;
use App\Egress\EgressResponse;
use App\Previews\Announce\AnnouncementCall;
use App\Previews\Announce\AnnouncementState;
use App\Previews\Announce\Dialect;
use App\Previews\Announce\Dialects\BitbucketCloudDialect;
use App\Previews\Announce\Dialects\BitbucketServerDialect;
use App\Previews\Announce\Dialects\GitHubDialect;
use App\Previews\Announce\Dialects\GitLabDialect;
use App\Previews\Announce\PreviewAnnouncement;
use PHPUnit\Framework\TestCase;

/**
 * Five providers, five vocabularies (§8.20.5).
 *
 * 🛑 **These assertions exist because §8.20.5 makes their failures
 * invisible.** "Never failing a build" means a dialect that sends GitHub's
 * `failure` to GitLab — which wants `failed` — gets a 400, degrades, and
 * reports nothing to anybody except an audit row. The feature then simply
 * does not work for that provider, silently, for as long as nobody looks.
 *
 * So every vocabulary and every path is pinned here, where a wrong string is
 * a red test rather than a quiet 400. A unit test rather than a feature
 * test on purpose: these are pure functions over a value object, and what is
 * being checked is the literal bytes DocUp would put on the wire.
 */
final class PreviewDialectTest extends TestCase
{
    private const string SHA = 'f00dcafef00dcafef00dcafef00dcafef00dcafe';

    private const string URL = 'https://acme--pr-41.previews.example.test/en/pr-41/';

    /**
     * 🛑 GitHub's states, and `failure` rather than `failed`.
     *
     * A closed pull request reports `success`, not a failure: GitHub shows
     * the last status for a context indefinitely, so a red check would
     * outlive the preview it describes.
     */
    public function test_github_status_vocabulary(): void
    {
        $dialect = new GitHubDialect;

        self::assertSame('pending', $this->state($dialect, AnnouncementState::Pending));
        self::assertSame('success', $this->state($dialect, AnnouncementState::Ready));
        self::assertSame('failure', $this->state($dialect, AnnouncementState::Failed));
        self::assertSame('success', $this->state($dialect, AnnouncementState::Removed));
    }

    /** 🛑 `failed` and `running` — GitLab's set, which is not GitHub's. */
    public function test_gitlab_status_vocabulary(): void
    {
        $dialect = new GitLabDialect;

        self::assertSame('running', $this->state($dialect, AnnouncementState::Pending));
        self::assertSame('success', $this->state($dialect, AnnouncementState::Ready));
        self::assertSame('failed', $this->state($dialect, AnnouncementState::Failed));
    }

    /** 🛑 Upper case, and `INPROGRESS` with no underscore. */
    public function test_bitbucket_status_vocabularies(): void
    {
        $cloud = new BitbucketCloudDialect;

        self::assertSame('INPROGRESS', $this->state($cloud, AnnouncementState::Pending));
        self::assertSame('SUCCESSFUL', $this->state($cloud, AnnouncementState::Ready));
        self::assertSame('FAILED', $this->state($cloud, AnnouncementState::Failed));

        $server = new BitbucketServerDialect;
        $announcement = $this->announcement(AnnouncementState::Pending, 'PROJ/platform', 'https://git.example.test');

        self::assertSame('INPROGRESS', $this->field($server->status($announcement), 'state'));
    }

    /**
     * 🛑 GitLab's project path is one URL-encoded segment.
     *
     * Sent as `acme/platform` it is two path segments and GitLab answers 404
     * for a project it can see perfectly well.
     */
    public function test_gitlab_encodes_the_project_path(): void
    {
        $call = (new GitLabDialect)->status(
            $this->announcement(AnnouncementState::Ready, apiBase: 'https://gitlab.example.test'),
        );

        self::assertSame(
            'https://gitlab.example.test/api/v4/projects/acme%2Fplatform/statuses/'.self::SHA,
            $call->url,
        );
    }

    /**
     * 🛑 GitHub edits a comment at `/issues/comments/{id}` — no issue number.
     *
     * The plausible `/issues/{number}/comments/{id}` is a 404, which §8.20.5
     * degrades, so a pull request would collect one comment per push with
     * every test passing.
     */
    public function test_github_comment_paths(): void
    {
        $dialect = new GitHubDialect;
        $announcement = $this->announcement(AnnouncementState::Ready);

        $create = $dialect->createComment($announcement);
        $update = $dialect->updateComment($announcement, '99');

        self::assertSame('POST', $create->method);
        self::assertSame('https://api.github.com/repos/acme/platform/issues/41/comments', $create->url);
        self::assertTrue($create->yieldsCommentRef, 'the create call must be the one that yields an id');

        self::assertSame('PATCH', $update->method);
        self::assertSame('https://api.github.com/repos/acme/platform/issues/comments/99', $update->url);
        self::assertFalse($update->yieldsCommentRef);
    }

    /** 🛑 Bitbucket Cloud nests the body under `content.raw`; nothing else works. */
    public function test_bitbucket_cloud_nests_the_comment_body(): void
    {
        $call = (new BitbucketCloudDialect)->createComment(
            $this->announcement(AnnouncementState::Ready, apiBase: 'https://api.bitbucket.org'),
        );

        self::assertSame(
            'https://api.bitbucket.org/2.0/repositories/acme/platform/pullrequests/41/comments',
            $call->url,
        );

        /*
         * Asserted on the encoded body rather than through a decoded shape,
         * because the thing under test is the bytes: a dialect that nested
         * the text one level too deep would still decode to *an* array with
         * *a* `raw` in it somewhere.
         */
        self::assertStringContainsString('{"content":{"raw":"', $call->body);
        self::assertStringContainsString('docup:preview', $call->body);
    }

    /**
     * 🛑 Bitbucket Data Center's modern build-status path, and its split of
     * `PROJECTKEY/slug` back into the two segments its REST API wants.
     */
    public function test_bitbucket_server_splits_the_project_and_slug(): void
    {
        $call = (new BitbucketServerDialect)->status(
            $this->announcement(AnnouncementState::Ready, 'PROJ/platform', 'https://git.example.test'),
        );

        self::assertInstanceOf(AnnouncementCall::class, $call);
        self::assertSame(
            'https://git.example.test/rest/api/1.0/projects/PROJ/repos/platform/commits/'.self::SHA.'/builds',
            $call->url,
        );
    }

    /**
     * 🛑 An unsplittable name yields no call at all.
     *
     * Bitbucket Data Center has no `owner/name`, so a value without a `/` is
     * a payload this code did not expect — and half of it in a URL path
     * would address whatever that path happens to address.
     */
    public function test_bitbucket_server_refuses_a_name_it_cannot_split(): void
    {
        $dialect = new BitbucketServerDialect;
        $announcement = $this->announcement(AnnouncementState::Ready, 'platform', 'https://git.example.test');

        self::assertNull($dialect->status($announcement));
        self::assertNull($dialect->createComment($announcement));
    }

    /**
     * 🛑 Bitbucket Data Center cannot edit from what DocUp stores.
     *
     * A `PUT` needs the comment's `version` for optimistic locking and we
     * store only the identifier, so a re-point posts nothing rather than a
     * second comment.
     */
    public function test_bitbucket_server_cannot_edit_a_comment(): void
    {
        self::assertNull(
            (new BitbucketServerDialect)->updateComment(
                $this->announcement(AnnouncementState::Ready, 'PROJ/platform', 'https://git.example.test'),
                '7',
            ),
        );
    }

    /**
     * 🛑 GitLab wants `PRIVATE-TOKEN`; the other three want Bearer.
     *
     * GitLab answers a personal access token sent as Bearer with a 401 that
     * is indistinguishable from a revoked credential, so an operator rotates
     * a working token.
     */
    public function test_authorisation_headers_differ_by_provider(): void
    {
        self::assertSame(['PRIVATE-TOKEN' => 'tok'], (new GitLabDialect)->authorise('tok'));

        self::assertSame('Bearer tok', (new GitHubDialect)->authorise('tok')['Authorization']);
        self::assertSame('Bearer tok', (new BitbucketCloudDialect)->authorise('tok')['Authorization']);
        self::assertSame('Bearer tok', (new BitbucketServerDialect)->authorise('tok')['Authorization']);
    }

    /** Every dialect reads its own comment identifier out of its own shape. */
    public function test_every_dialect_reads_a_comment_identifier(): void
    {
        $response = new EgressResponse(201, [], (string) json_encode(['id' => 4242]), '203.0.113.9');

        foreach ([new GitHubDialect, new GitLabDialect, new BitbucketCloudDialect, new BitbucketServerDialect] as $dialect) {
            self::assertSame('4242', $dialect->commentRef($response), $dialect::class);
        }

        /*
         * 🛑 Null rather than a guess. A response that is not the expected
         * shape means the identifier is unknown, and inventing one would
         * make the next push edit a comment that is not ours.
         */
        self::assertNull(
            (new GitHubDialect)->commentRef(new EgressResponse(201, [], '{"nope":true}', '203.0.113.9')),
        );
    }

    /**
     * §8.20.5's "changed files", as the mounts the pull request affects, and
     * the marker line that lets the comment be found again.
     */
    public function test_the_comment_body_names_the_url_and_the_mounts(): void
    {
        $body = $this->announcement(AnnouncementState::Ready)->body();

        self::assertStringContainsString('<!-- docup:preview -->', $body);
        self::assertStringContainsString(self::URL, $body);
        self::assertStringContainsString('`/api`', $body);
        self::assertStringContainsString('f00dcaf', $body);
    }

    /** The link is given while the build runs, because Bitbucket requires one. */
    public function test_a_pending_preview_still_carries_its_link(): void
    {
        $body = $this->announcement(AnnouncementState::Pending)->body();

        self::assertStringContainsString('Building', $body);
        self::assertStringContainsString(self::URL, $body);
    }

    /** A closed pull request's comment names no mounts: there is nothing to read. */
    public function test_a_removed_preview_names_no_mounts(): void
    {
        $body = $this->announcement(AnnouncementState::Removed)->body();

        self::assertStringContainsString('removed', $body);
        self::assertStringNotContainsString('`/api`', $body);
    }

    private function state(object $dialect, AnnouncementState $state): ?string
    {
        /** @var Dialect $dialect */
        return $this->field($dialect->status($this->announcement($state)), 'state');
    }

    /** The field a call's JSON body carries, for the vocabulary assertions. */
    private function field(?AnnouncementCall $call, string $key): ?string
    {
        if (! $call instanceof AnnouncementCall) {
            return null;
        }

        /** @var array<string, mixed> $payload */
        $payload = json_decode($call->body, true, 8, JSON_THROW_ON_ERROR);
        $value = $payload[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    private function announcement(
        AnnouncementState $state,
        string $fullName = 'acme/platform',
        string $apiBase = 'https://api.github.com',
    ): PreviewAnnouncement {
        return new PreviewAnnouncement(
            state: $state,
            apiBase: $apiBase,
            repositoryFullName: $fullName,
            number: 41,
            headSha: self::SHA,
            token: new SecretString('tok'),
            url: self::URL,
            mountPaths: ['api'],
        );
    }
}
