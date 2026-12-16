<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Source;

use App\Auth\OrganisationContext;
use App\Credentials\CredentialKind;
use App\Credentials\CredentialVault;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Models\Organisation;
use App\Models\RepositoryCredential;
use App\Source\Hosting\HostingRefused;
use App\Source\Hosting\HostingRejection;
use App\Source\Hosting\ListedRepository;
use App\Source\Hosting\ProviderHosting;
use App\Source\Hosting\RepositoryPage;
use App\Source\Provider;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * What a connected credential can reach (§8.3.7), through the real egress
 * client with only the wire replaced (§8.3.9).
 *
 * 🛑 "Names and descriptions MUST be treated as untrusted input." So is every
 * address in an answer, and most of this file is about a provider that has
 * been taken over.
 */
final class ProviderHostingTest extends TestCase
{
    use DatabaseTransactions;

    private const string TOKEN = 'test-token-for-a-listing';

    private const string GITHUB_LIST = 'https://api.github.com/user/repos?sort=full_name&per_page=30&page=1';

    private const string BITBUCKET_FIELDS = '&fields=next%2Cvalues.uuid%2Cvalues.full_name%2Cvalues.is_private%2Cvalues.mainbranch.name%2Cvalues.description';

    private Organisation $organisation;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Hosting Co',
            'slug' => 'hosting-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($this->organisation->id);

        $this->transport = new FakeTransport;
        $this->app->instance(Transport::class, $this->transport);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)
            ->stable('api.github.com', ['140.82.121.6'])
            ->stable('github.example.org', ['140.82.121.7'])
            ->stable('api.bitbucket.org', ['104.192.136.1'])
            ->stable('git.example.org', ['104.192.136.2']));
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** GitHub: the list, the token on the request, and the audit entry for opening it. */
    public function test_a_github_credential_lists_its_repositories(): void
    {
        $this->transport->json(self::GITHUB_LIST, [[
            'id' => 1296269,
            'full_name' => 'acme/handbook',
            'private' => true,
            'archived' => false,
            'default_branch' => 'main',
            'description' => 'How we work',
            'clone_url' => 'https://somewhere-else.example/acme/handbook.git',
        ]]);

        $credential = $this->credential(Provider::GitHub, 'github.com');
        $page = $this->hosting()->repositories($credential);

        $this->assertCount(1, $page->repositories);
        $this->assertNull($page->next);
        $this->assertSame(0, $page->refused);

        $listed = $page->repositories[0];
        $this->assertSame('1296269', $listed->id);
        $this->assertSame('acme/handbook', $listed->fullName);
        $this->assertTrue($listed->private);
        $this->assertFalse($listed->archived);
        $this->assertSame('main', $listed->defaultBranch);
        $this->assertSame('How we work', $listed->description);

        // 🛑 Built from the credential's host. The answer's own address is ignored.
        $this->assertSame('https://github.com/acme/handbook', $listed->cloneUrl);

        $headers = $this->transport->requests[0]['headers'];
        $this->assertSame('Bearer '.self::TOKEN, $headers['Authorization']);
        $this->assertSame('DocUp', $headers['User-Agent']);

        $this->assertTrue(DB::table('audit_events')
            ->where('action', 'credential.opened')
            ->where('subject_id', $credential->id)
            ->exists());
    }

    /** A full page has a next one, and an owner narrows the list. */
    public function test_github_pages_by_number_and_by_organisation(): void
    {
        $full = array_map(
            static fn (int $n): array => ['id' => $n, 'full_name' => "acme/repo-{$n}", 'private' => false],
            range(1, 30),
        );
        $this->transport->json('https://api.github.com/orgs/acme/repos?sort=full_name&per_page=30&page=2', $full);

        $page = $this->hosting()->repositories($this->credential(Provider::GitHub, 'github.com'), 'acme', '2');

        $this->assertCount(30, $page->repositories);
        $this->assertSame('3', $page->next);
        $this->assertFalse($page->repositories[0]->private);
    }

    /** Enterprise Server's API is on the server itself. */
    public function test_github_enterprise_is_asked_at_its_own_address(): void
    {
        $this->transport->json('https://github.example.org/api/v3/user/orgs?per_page=100', [
            ['login' => 'platform'],
            ['login' => '../../admin'],
            ['login' => 7],
        ]);

        $this->assertSame(['platform'], $this->hosting()->owners($this->credential(Provider::GitHub, 'github.example.org')));
    }

    /** Bitbucket Cloud: workspaces, then one workspace's repositories. */
    public function test_a_bitbucket_credential_lists_workspaces_and_their_repositories(): void
    {
        $this->transport->json('https://api.bitbucket.org/2.0/user/workspaces?pagelen=100', [
            'values' => [['workspace' => ['slug' => 'acme']], ['workspace' => ['slug' => 'other']]],
        ]);
        $this->transport->json(
            'https://api.bitbucket.org/2.0/repositories/acme?pagelen=50&page=1&sort=full_name'.self::BITBUCKET_FIELDS,
            [
                'next' => 'https://attacker.example/2.0/repositories/acme?page=2',
                'values' => [[
                    'uuid' => '{585074DE-7b60-4fd1-81ed-e0bc7fafbda5}',
                    'full_name' => 'acme/handbook',
                    'is_private' => true,
                    'mainbranch' => ['name' => 'trunk'],
                    'description' => '',
                ]],
            ],
        );

        $credential = $this->credential(Provider::BitbucketCloud, 'bitbucket.org');
        $hosting = $this->hosting();

        $this->assertSame(['acme', 'other'], $hosting->owners($credential));

        $page = $hosting->repositories($credential, 'acme');

        // 🛑 A number, not the address the answer gave.
        $this->assertSame('2', $page->next);
        $this->assertSame('585074de-7b60-4fd1-81ed-e0bc7fafbda5', $page->repositories[0]->id);
        $this->assertSame('https://bitbucket.org/acme/handbook', $page->repositories[0]->cloneUrl);
        $this->assertSame('trunk', $page->repositories[0]->defaultBranch);
        $this->assertNull($page->repositories[0]->description);
    }

    /** Bitbucket Cloud has no list of everything, so a workspace must be named. */
    public function test_bitbucket_cloud_needs_a_workspace(): void
    {
        $this->assertRefused(
            HostingRejection::OwnerRequired,
            fn (): RepositoryPage => $this->hosting()->repositories($this->credential(Provider::BitbucketCloud, 'bitbucket.org')),
        );
        $this->assertSame([], $this->transport->requests);
    }

    /** Bitbucket Server pages by offset and clones from `/scm/`. */
    public function test_bitbucket_server_has_its_own_shape(): void
    {
        $this->transport->json('https://git.example.org/rest/api/1.0/projects?limit=100', [
            'values' => [['key' => 'DOCS'], ['key' => '~ada']],
        ]);
        $this->transport->json('https://git.example.org/rest/api/1.0/projects/DOCS/repos?limit=50&start=50', [
            'isLastPage' => false,
            'values' => [
                ['id' => 42, 'slug' => 'handbook', 'project' => ['key' => 'DOCS'], 'public' => false],
                ['id' => 43, 'slug' => 'no-project'],
            ],
        ]);

        $credential = $this->credential(Provider::BitbucketServer, 'git.example.org');

        // A personal project's repositories are in the list of all of them.
        $this->assertSame(['DOCS'], $this->hosting()->owners($credential));

        $page = $this->hosting()->repositories($credential, 'DOCS', '2');

        $this->assertSame('3', $page->next);
        $this->assertSame(1, $page->refused);
        $this->assertSame('DOCS/handbook', $page->repositories[0]->fullName);
        $this->assertSame('https://git.example.org/scm/DOCS/handbook', $page->repositories[0]->cloneUrl);
        $this->assertTrue($page->repositories[0]->private);
    }

    /**
     * 🛑 §8.3.7: what does not fit is left out and counted, and the rest of
     * the page still arrives.
     */
    public function test_entries_that_cannot_be_trusted_are_left_out(): void
    {
        $this->transport->json(self::GITHUB_LIST, [
            ['id' => 1, 'full_name' => 'acme/good', 'description' => "One\nline \u{202E}reversed\u{0007}"],
            ['id' => 2, 'full_name' => 'acme/../../etc'],
            ['id' => 3, 'full_name' => 'acme/x@attacker.example'],
            ['id' => 4, 'full_name' => "acme/new\nline"],
            ['id' => 5, 'full_name' => 'acme/query?x=1'],
            ['id' => 6, 'full_name' => 'no-owner'],
            ['id' => 'not-a-number', 'full_name' => 'acme/bad-id'],
            ['full_name' => 'acme/no-id'],
            ['id' => 7, 'full_name' => 'acme/'.str_repeat('x', 400)],
        ]);

        $page = $this->hosting()->repositories($this->credential(Provider::GitHub, 'github.com'));

        $this->assertSame(['acme/good'], array_map(static fn (ListedRepository $r): string => $r->fullName, $page->repositories));
        $this->assertSame(8, $page->refused);
        $this->assertSame('One line reversed', $page->repositories[0]->description);

        // Nothing said, so nothing is claimed to be public.
        $this->assertTrue($page->repositories[0]->private);
    }

    /** A cursor and an owner are the caller's, and neither becomes part of an address unchecked. */
    #[DataProvider('questionsNobodyWasOffered')]
    public function test_a_malformed_question_is_refused_before_the_credential_is_opened(?string $owner, ?string $cursor): void
    {
        $credential = $this->credential(Provider::GitHub, 'github.com');

        $this->assertRefused(
            HostingRejection::BadRequest,
            fn (): RepositoryPage => $this->hosting()->repositories($credential, $owner, $cursor),
        );

        $this->assertSame([], $this->transport->requests);
        $this->assertNull($credential->refresh()->last_used_at);
    }

    /** @return iterable<string, array{0: string|null, 1: string|null}> */
    public static function questionsNobodyWasOffered(): iterable
    {
        yield 'an owner with a path in it' => ['acme/../../user', null];
        yield 'an owner that is a parent directory' => ['..', null];
        yield 'an owner with a dot in it' => ['acme.docs', null];
        yield 'an owner with a query in it' => ['acme?page=2', null];
        yield 'an owner that is this directory' => ['.', null];
        yield 'an owner with a line after it' => ["acme\n", null];
        yield 'an empty owner' => ['', null];
        yield 'a cursor that is an address' => [null, 'https://attacker.example/'];
        yield 'page nought' => [null, '0'];
        yield 'a negative page' => [null, '-1'];
        yield 'a page past any list' => [null, '10000'];
        yield 'a cursor with a newline' => [null, "2\n"];
    }

    /** Each kind of refusal says which one it is, so the operator knows what to do. */
    #[DataProvider('refusals')]
    public function test_a_providers_refusal_is_named(int $status, HostingRejection $expected): void
    {
        $this->transport->raw(self::GITHUB_LIST, '{"message":"the provider says '.self::TOKEN.'"}', $status);

        $refused = $this->assertRefused(
            $expected,
            fn (): RepositoryPage => $this->hosting()->repositories($this->credential(Provider::GitHub, 'github.com')),
        );

        // 🛑 The provider's words may repeat the request, token included.
        $this->assertStringNotContainsString(self::TOKEN, $refused->getMessage());
        $this->assertSame('github.com', $refused->host);
        $this->assertSame($status, $refused->status);
    }

    /** @return iterable<string, array{0: int, 1: HostingRejection}> */
    public static function refusals(): iterable
    {
        yield 'the token is wrong' => [401, HostingRejection::Unauthorised];
        yield 'the token may not' => [403, HostingRejection::Forbidden];
        yield 'the token may not, politely' => [404, HostingRejection::Forbidden];
        yield 'the request was not acceptable' => [422, HostingRejection::Rejected];
        yield 'too many requests' => [429, HostingRejection::RateLimited];
        yield 'the provider is broken' => [502, HostingRejection::UnexpectedAnswer];
    }

    /** GitHub says "too many requests" with a 403, and it is not a permission problem. */
    public function test_githubs_rate_limit_is_not_mistaken_for_a_permission(): void
    {
        $this->transport->raw(self::GITHUB_LIST, '{}', 403, ['x-ratelimit-remaining' => ['0']]);

        $this->assertRefused(
            HostingRejection::RateLimited,
            fn (): RepositoryPage => $this->hosting()->repositories($this->credential(Provider::GitHub, 'github.com')),
        );
    }

    /** An answer that is not the API's is refused, never read as an empty list. */
    #[DataProvider('answersThatAreNotLists')]
    public function test_an_answer_of_the_wrong_shape_is_not_an_empty_list(string $body): void
    {
        $this->transport->raw(self::GITHUB_LIST, $body, 200, ['content-type' => ['application/json']]);

        $this->assertRefused(
            HostingRejection::UnexpectedAnswer,
            fn (): RepositoryPage => $this->hosting()->repositories($this->credential(Provider::GitHub, 'github.com')),
        );
    }

    /** @return iterable<string, array{0: string}> */
    public static function answersThatAreNotLists(): iterable
    {
        yield 'a sign-in page' => ['<!doctype html><title>Sign in</title>'];
        yield 'an object' => ['{"repositories": []}'];
        yield 'a list of something else' => ['["acme/handbook"]'];
    }

    /** A deploy key and a GitHub App's key are not API tokens, and are not opened to find that out. */
    public function test_a_key_is_not_an_api_token(): void
    {
        $credential = app(CredentialVault::class)->store(
            $this->organisation->id,
            CredentialKind::DeployKey,
            Provider::GitHub,
            'github.com',
            'A deploy key',
            ['private_key' => 'not-a-real-key'],
        );

        $this->assertRefused(HostingRejection::NoApiToken, fn (): array => $this->hosting()->owners($credential));
        $this->assertNull($credential->refresh()->last_used_at);
    }

    /** A provider DocUp has no client for says so, and is not asked. */
    public function test_a_provider_without_a_client_is_refused(): void
    {
        foreach ([Provider::GitLab, Provider::Gitea, Provider::Forgejo, Provider::Generic] as $provider) {
            $this->assertRefused(
                HostingRejection::ProviderUnsupported,
                fn (): array => $this->hosting()->owners($this->credential($provider, 'git.example.org')),
            );
        }

        $this->assertSame([], $this->transport->requests);
    }

    /** §8.3.9: a host that resolves to a private address is not asked, and the refusal says unreachable. */
    public function test_the_egress_policy_applies(): void
    {
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)->stable('api.github.com', ['10.0.0.5']));

        $this->assertRefused(
            HostingRejection::Unreachable,
            fn (): array => $this->hosting()->owners($this->credential(Provider::GitHub, 'github.com')),
        );
        $this->assertSame([], $this->transport->requests);
    }

    /** Every refusal has a sentence for the operator, in each language (§9.5.2). */
    public function test_every_refusal_has_its_words(): void
    {
        foreach (['en', 'fr'] as $locale) {
            $this->app->setLocale($locale);

            foreach (HostingRejection::cases() as $rejection) {
                $refused = new HostingRefused($rejection);

                $this->assertStringNotContainsString('dashboard.', $refused->userMessage(), "{$locale}: {$rejection->value}");
                $this->assertSame($rejection->value, $refused->identifier());
            }
        }
    }

    private function hosting(): ProviderHosting
    {
        return app(ProviderHosting::class);
    }

    private function credential(Provider $provider, string $host): RepositoryCredential
    {
        return app(CredentialVault::class)->store(
            $this->organisation->id,
            CredentialKind::PersonalAccessToken,
            $provider,
            $host,
            'A token',
            ['token' => self::TOKEN],
        );
    }

    /** @param  \Closure(): mixed  $attempt */
    private function assertRefused(HostingRejection $expected, \Closure $attempt): HostingRefused
    {
        try {
            $attempt();
        } catch (HostingRefused $refused) {
            $this->assertSame($expected, $refused->rejection);

            return $refused;
        }

        $this->fail("expected {$expected->value}, and nothing was refused");
    }
}
